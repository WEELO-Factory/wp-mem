<?php
/**
 * WordPress Abilities API operations for wp-mem block authoring and manipulation.
 *
 * Covers roadmap features #5-#14 and #24-#25:
 * - #5  Headings, lists, checklists, toggles, quotes, dividers and callouts
 * - #6  Inline text styles, links and code
 * - #7  Insert blocks with a slash menu
 * - #8  Type Markdown to format a block
 * - #9  Actions on individual blocks
 * - #10 Convert one block type to another
 * - #11 Drag blocks into a new order
 * - #12 Select several blocks together
 * - #13 Formatted code snippets
 * - #14 Simple grids inside documents
 * - #24 Links between pages
 * - #25 Standalone page references in a document
 *
 * Loaded solely during wp_abilities_api_init by includes/abilities.php.
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

/**
 * Return the workspace block catalog with slash command aliases and transform metadata.
 *
 * @return array<int, array<string, mixed>>
 */
function wp_mem_mcp_blocks_catalog(): array {
	$linkable = function_exists( 'wp_mem_feature_27_get_linkable_blocks' )
		? wp_mem_feature_27_get_linkable_blocks()
		: array(
			'core/paragraph',
			'core/heading',
			'core/list',
			'core/quote',
			'core/code',
			'core/table',
			'core/details',
		);

	$entries = array(
		array(
			'type'              => 'paragraph',
			'name'              => 'core/paragraph',
			'title'             => 'Paragraph',
			'description'       => 'Plain or inline-formatted body text paragraph.',
			'category'          => 'text',
			'command'           => '/paragraph',
			'aliases'           => array( 'paragraph', 'p', 'text' ),
			'supportsInline'    => true,
			'convertibleTo'     => array( 'heading', 'quote', 'callout', 'list', 'checklist' ),
			'attributesSummary' => 'text, anchor',
		),
		array(
			'type'              => 'heading',
			'name'              => 'core/heading',
			'title'             => 'Heading',
			'description'       => 'Section heading from level 1 to 6.',
			'category'          => 'text',
			'command'           => '/heading',
			'aliases'           => array( 'heading', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'title' ),
			'supportsInline'    => true,
			'convertibleTo'     => array( 'paragraph', 'quote', 'callout' ),
			'attributesSummary' => 'text, level (1-6), anchor',
		),
		array(
			'type'              => 'list',
			'name'              => 'core/list',
			'title'             => 'List',
			'description'       => 'Bulleted or numbered list of items.',
			'category'          => 'text',
			'command'           => '/list',
			'aliases'           => array( 'list', 'ul', 'ol', 'bullet', 'bullets', 'numbered', 'ordered' ),
			'supportsInline'    => true,
			'convertibleTo'     => array( 'checklist', 'list', 'paragraph' ),
			'attributesSummary' => 'items, ordered (boolean), anchor',
		),
		array(
			'type'              => 'checklist',
			'name'              => 'wp-mem/checklist',
			'title'             => 'Checklist',
			'description'       => 'Interactive wp-mem checklist with persistent task item states.',
			'category'          => 'text',
			'command'           => '/checklist',
			'aliases'           => array( 'checklist', 'todo', 'tasks', 'checkbox', 'check' ),
			'supportsInline'    => true,
			'convertibleTo'     => array( 'list' ),
			'attributesSummary' => 'checklistItems ([{id, text, checked}]) or items, anchor',
		),
		array(
			'type'              => 'details',
			'name'              => 'core/details',
			'title'             => 'Details (Toggle)',
			'description'       => 'Collapsible toggle section with a summary heading and nested blocks (use /toggle or /details; > starts a Quote in WordPress).',
			'category'          => 'text',
			'command'           => '/details',
			'aliases'           => array( 'details', 'toggle', 'accordion', 'collapsible' ),
			'supportsInline'    => false,
			'convertibleTo'     => array(),
			'attributesSummary' => 'summary, body, open (boolean), anchor',
		),
		array(
			'type'              => 'quote',
			'name'              => 'core/quote',
			'title'             => 'Quote',
			'description'       => 'Quoted passage with optional citation (triggered by > Space in the editor).',
			'category'          => 'text',
			'command'           => '/quote',
			'aliases'           => array( 'quote', 'blockquote', 'citation' ),
			'supportsInline'    => true,
			'convertibleTo'     => array( 'callout', 'paragraph' ),
			'attributesSummary' => 'text or body, citation, anchor',
		),
		array(
			'type'              => 'separator',
			'name'              => 'core/separator',
			'title'             => 'Separator (Divider)',
			'description'       => 'Horizontal rule separating sections.',
			'category'          => 'design',
			'command'           => '/separator',
			'aliases'           => array( 'separator', 'divider', 'hr', 'line' ),
			'supportsInline'    => false,
			'convertibleTo'     => array(),
			'attributesSummary' => 'anchor',
		),
		array(
			'type'              => 'callout',
			'name'              => 'wp-mem/callout',
			'title'             => 'Callout',
			'description'       => 'Highlighted wp-mem callout box with nested blocks, tone (info, warning, success, danger, neutral), trusted WordPress icon, core color supports, and optional citation.',
			'category'          => 'design',
			'command'           => '/callout',
			'aliases'           => array( 'callout', 'notice', 'alert', 'info', 'warning', 'success', 'danger', 'note', 'tip' ),
			'supportsInline'    => true,
			'convertibleTo'     => array( 'quote', 'paragraph' ),
			'attributesSummary' => 'text or body, tone, icon, citation, backgroundColor, textColor, anchor',
		),
		array(
			'type'              => 'code',
			'name'              => 'core/code',
			'title'             => 'Code',
			'description'       => 'Escaped literal code snippet preserving whitespace, angle brackets and entities.',
			'category'          => 'text',
			'command'           => '/code',
			'aliases'           => array( 'code', 'snippet', 'pre' ),
			'supportsInline'    => false,
			'convertibleTo'     => array(),
			'attributesSummary' => 'code, anchor',
		),
		array(
			'type'              => 'table',
			'name'              => 'core/table',
			'title'             => 'Table',
			'description'       => 'Structured rectangular grid with optional header and footer sections.',
			'category'          => 'text',
			'command'           => '/table',
			'aliases'           => array( 'table', 'grid' ),
			'supportsInline'    => false,
			'convertibleTo'     => array(),
			'attributesSummary' => 'head, body, foot, caption (via edit-table-block)',
		),
		array(
			'type'              => 'page-link',
			'name'              => 'core/navigation',
			'title'             => 'Page Link',
			'description'       => 'Standalone workspace page reference using a native navigation page link.',
			'category'          => 'widgets',
			'command'           => '/page-link',
			'aliases'           => array( 'page-link', 'pagelink', 'reference', 'page' ),
			'supportsInline'    => false,
			'convertibleTo'     => array(),
			'attributesSummary' => 'targetPageId, label (via insert-page-reference)',
		),
		array(
			'type'              => 'button',
			'name'              => 'core/buttons',
			'title'             => 'Button Reference',
			'description'       => 'Standalone linked button referencing a readable workspace page.',
			'category'          => 'design',
			'command'           => '/button',
			'aliases'           => array( 'button', 'buttons', 'cta' ),
			'supportsInline'    => false,
			'convertibleTo'     => array(),
			'attributesSummary' => 'targetPageId, label (via insert-page-reference)',
		),
	);

	foreach ( $entries as $index => $entry ) {
		$entries[ $index ]['linkable'] = in_array( $entry['name'], $linkable, true );
	}

	return $entries;
}

/**
 * Resolve a slash command or alias to a supported insertable block type and defaults.
 *
 * @param string $raw_command Command string with or without leading slash.
 * @return array{type:string,defaults:array<string,mixed>}|null
 */
function wp_mem_mcp_blocks_resolve_command( string $raw_command ): ?array {
	$token = strtolower( trim( $raw_command ) );
	if ( '' === $token ) {
		return null;
	}
	if ( str_starts_with( $token, '/' ) ) {
		$token = ltrim( $token, '/' );
	}
	if ( '' === $token ) {
		return null;
	}

	$heading_levels = array(
		'h1' => 1,
		'h2' => 2,
		'h3' => 3,
		'h4' => 4,
		'h5' => 5,
		'h6' => 6,
	);
	if ( isset( $heading_levels[ $token ] ) ) {
		return array(
			'type'     => 'heading',
			'defaults' => array( 'level' => $heading_levels[ $token ] ),
		);
	}

	$callout_tones = array(
		'info'    => 'info',
		'tip'     => 'info',
		'warning' => 'warning',
		'alert'   => 'warning',
		'success' => 'success',
		'danger'  => 'danger',
		'note'    => 'neutral',
	);
	if ( isset( $callout_tones[ $token ] ) ) {
		return array(
			'type'     => 'callout',
			'defaults' => array( 'tone' => $callout_tones[ $token ] ),
		);
	}

	if ( in_array( $token, array( 'ol', 'ordered', 'numbered' ), true ) ) {
		return array(
			'type'     => 'list',
			'defaults' => array( 'ordered' => true ),
		);
	}
	if ( in_array( $token, array( 'ul', 'bullet', 'bullets' ), true ) ) {
		return array(
			'type'     => 'list',
			'defaults' => array( 'ordered' => false ),
		);
	}

	$insertable_types = array(
		'paragraph',
		'heading',
		'list',
		'checklist',
		'details',
		'quote',
		'separator',
		'callout',
		'code',
	);

	foreach ( wp_mem_mcp_blocks_catalog() as $entry ) {
		if ( ! in_array( $entry['type'], $insertable_types, true ) ) {
			continue;
		}
		if (
			$token === $entry['type'] ||
			$token === strtolower( $entry['name'] ) ||
			in_array( $token, $entry['aliases'], true )
		) {
			return array(
				'type'     => $entry['type'],
				'defaults' => array(),
			);
		}
	}

	return null;
}

/**
 * Retrieve a workspace document post object by ID.
 *
 * @param int $page_id Document ID.
 * @return WP_Post|null
 */
function wp_mem_mcp_blocks_get_post( int $page_id ): ?WP_Post {
	if ( $page_id <= 0 ) {
		return null;
	}
	if ( function_exists( 'wp_mem_document_get_page' ) ) {
		return wp_mem_document_get_page( $page_id );
	}
	$post = get_post( $page_id );
	if ( ! ( $post instanceof WP_Post ) || ! in_array( $post->post_type, array( 'page', 'post', 'wp_mem_record' ), true ) ) {
		return null;
	}
	return $post;
}

/**
 * Permission helper checking whether the current user can edit the requested document.
 *
 * Honors native edit_post capabilities and explicit wp-mem sharing edit grants.
 *
 * @param array<string, mixed> $input Ability input.
 * @return bool
 */
function wp_mem_mcp_blocks_can_edit( array $input ): bool {
	$page_id = isset( $input['pageId'] ) ? absint( $input['pageId'] ) : 0;
	$post    = wp_mem_mcp_blocks_get_post( $page_id );
	if ( ! $post ) {
		return false;
	}
	if ( function_exists( 'wp_mem_document_can_edit' ) ) {
		return wp_mem_document_can_edit( $post );
	}
	return current_user_can( 'edit_post', $post->ID );
}

/**
 * Validate that a target ID refers to a readable, non-trashed workspace page.
 *
 * @param int $target_id Target page ID.
 * @return WP_Post|null
 */
function wp_mem_mcp_blocks_get_readable_target_page( int $target_id ): ?WP_Post {
	if ( function_exists( 'wp_mem_feature_24_get_readable_target_page' ) ) {
		return wp_mem_feature_24_get_readable_target_page( $target_id );
	}
	$post = wp_mem_mcp_blocks_get_post( $target_id );
	if ( ! $post || 'page' !== $post->post_type ) {
		return null;
	}
	if ( in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
		return null;
	}
	if ( function_exists( 'wp_mem_document_can_read' ) ) {
		return wp_mem_document_can_read( $post ) ? $post : null;
	}
	return current_user_can( 'read_post', $post->ID ) ? $post : null;
}

/**
 * Compute the concurrency version hash for a document's persisted content.
 *
 * @param WP_Post $post Document post.
 * @return string
 */
function wp_mem_mcp_blocks_version( WP_Post $post ): string {
	return hash( 'sha256', (string) $post->post_content );
}

/**
 * Enforce optional optimistic concurrency check against a caller-supplied version token.
 *
 * @param WP_Post              $post  Current document post.
 * @param array<string, mixed> $input Ability input.
 * @return true|WP_Error
 */
function wp_mem_mcp_blocks_check_version( WP_Post $post, array $input ) {
	if ( ! isset( $input['version'] ) || '' === (string) $input['version'] ) {
		return true;
	}
	$expected = (string) $input['version'];
	$current  = wp_mem_mcp_blocks_version( $post );
	if ( ! hash_equals( $current, $expected ) ) {
		return new WP_Error(
			'wp_mem_stale_document',
			__( 'The document changed since it was last read. Refresh blocks and retry.', 'wp-mem' ),
			array( 'status' => 409 )
		);
	}
	return true;
}

/**
 * Parse a document's persisted post_content into meaningful top-level blocks,
 * dropping only whitespace-only freeform separators while preserving any real HTML blocks.
 *
 * @param string $content Raw post_content.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_mcp_blocks_parse_top_level( string $content ): array {
	if ( '' === trim( $content ) ) {
		return array();
	}
	$parsed = parse_blocks( $content );
	$result = array();
	foreach ( $parsed as $block ) {
		if ( ! is_array( $block ) ) {
			continue;
		}
		$has_name = isset( $block['blockName'] ) && is_string( $block['blockName'] ) && '' !== $block['blockName'];
		$has_html = isset( $block['innerHTML'] ) && '' !== trim( (string) $block['innerHTML'] );
		if ( ! $has_name && ! $has_html ) {
			continue;
		}
		$result[] = $block;
	}
	return array_values( $result );
}

/**
 * Serialize top-level blocks and persist them through WordPress's normal post update lifecycle.
 *
 * @param WP_Post                          $post   Document post.
 * @param array<int, array<string, mixed>> $blocks Updated top-level blocks.
 * @return WP_Post|WP_Error
 */
function wp_mem_mcp_blocks_save( WP_Post $post, array $blocks ) {
	$serialized = implode( "\n\n", array_map( 'serialize_block', array_values( $blocks ) ) );

	// Authorized guest editors (sharing edit grants) may lack unfiltered_html; avoid stripping
	// legitimate Gutenberg block wrappers that our sanitized builders already produced.
	$suspend_kses = ! current_user_can( 'unfiltered_html' ) && function_exists( 'kses_remove_filters' ) && function_exists( 'kses_init_filters' );
	if ( $suspend_kses ) {
		kses_remove_filters();
	}

	try {
		$saved = wp_update_post(
			wp_slash(
				array(
					'ID'           => (int) $post->ID,
					'post_content' => $serialized,
				)
			),
			true
		);
	} finally {
		if ( $suspend_kses ) {
			kses_init_filters();
		}
	}

	if ( is_wp_error( $saved ) ) {
		return new WP_Error(
			'wp_mem_blocks_save_failed',
			__( 'Could not save block changes.', 'wp-mem' ),
			array( 'status' => 500 )
		);
	}

	clean_post_cache( (int) $post->ID );
	$reloaded = wp_mem_mcp_blocks_get_post( (int) $post->ID );
	if ( ! $reloaded ) {
		return new WP_Error(
			'wp_mem_document_unavailable',
			__( 'Could not reload updated document.', 'wp-mem' ),
			array( 'status' => 404 )
		);
	}

	return $reloaded;
}

/**
 * Collect all wpMemBlockId values present anywhere in a block tree.
 *
 * @param array<int, array<string, mixed>> $blocks   Block tree.
 * @param array<string, bool>              $seen_ids Map populated by reference.
 * @return void
 */
function wp_mem_mcp_blocks_collect_seen_ids( array $blocks, array &$seen_ids ): void {
	foreach ( $blocks as $block ) {
		if ( ! is_array( $block ) ) {
			continue;
		}
		if ( isset( $block['attrs']['wpMemBlockId'] ) && is_string( $block['attrs']['wpMemBlockId'] ) && '' !== $block['attrs']['wpMemBlockId'] ) {
			$seen_ids[ $block['attrs']['wpMemBlockId'] ] = true;
		}
		if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			wp_mem_mcp_blocks_collect_seen_ids( $block['innerBlocks'], $seen_ids );
		}
	}
}

/**
 * Generate a unique wpMemBlockId not colliding with any existing ID in $seen_ids.
 *
 * @param array<string, bool> $seen_ids Map updated by reference.
 * @return string
 */
function wp_mem_mcp_blocks_generate_id( array &$seen_ids ): string {
	do {
		if ( function_exists( 'wp_mem_feature_27_generate_block_id' ) ) {
			$candidate = wp_mem_feature_27_generate_block_id();
		} else {
			$candidate = 'b-' . bin2hex( random_bytes( 5 ) );
		}
	} while ( isset( $seen_ids[ $candidate ] ) );

	$seen_ids[ $candidate ] = true;
	return $candidate;
}

/**
 * Remove a specific id="..." attribute from the first opening HTML tag in a snippet.
 *
 * @param string $html   HTML snippet.
 * @param string $anchor Anchor value to strip.
 * @return string
 */
function wp_mem_mcp_blocks_strip_root_id( string $html, string $anchor ): string {
	if ( '' === $html || '' === $anchor ) {
		return $html;
	}
	if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
		$processor = new WP_HTML_Tag_Processor( $html );
		if ( $processor->next_tag() && $processor->get_attribute( 'id' ) === $anchor ) {
			$processor->remove_attribute( 'id' );
			return $processor->get_updated_html();
		}
	}
	return $html;
}

/**
 * Recursively clone a block with fresh unique wpMemBlockId values and deduplicated manual anchors.
 *
 * @param array<string, mixed> $block    Parsed block.
 * @param array<string, bool>  $seen_ids Map of existing IDs in the document.
 * @return array<string, mixed>
 */
function wp_mem_mcp_blocks_clone_fresh_ids( array $block, array &$seen_ids ): array {
	$clone    = $block;
	$linkable = function_exists( 'wp_mem_feature_27_get_linkable_blocks' )
		? wp_mem_feature_27_get_linkable_blocks()
		: array();
	$name     = isset( $clone['blockName'] ) ? (string) $clone['blockName'] : '';

	if ( ! isset( $clone['attrs'] ) || ! is_array( $clone['attrs'] ) ) {
		$clone['attrs'] = array();
	}

	if ( isset( $clone['attrs']['wpMemBlockId'] ) || ( '' !== $name && in_array( $name, $linkable, true ) ) ) {
		$clone['attrs']['wpMemBlockId'] = wp_mem_mcp_blocks_generate_id( $seen_ids );
	}

	if ( ! empty( $clone['attrs']['anchor'] ) && is_string( $clone['attrs']['anchor'] ) ) {
		$old_anchor = $clone['attrs']['anchor'];
		unset( $clone['attrs']['anchor'] );
		if ( ! empty( $clone['innerHTML'] ) && is_string( $clone['innerHTML'] ) ) {
			$clone['innerHTML'] = wp_mem_mcp_blocks_strip_root_id( $clone['innerHTML'], $old_anchor );
		}
		if ( ! empty( $clone['innerContent'] ) && is_array( $clone['innerContent'] ) ) {
			foreach ( $clone['innerContent'] as $chunk_idx => $chunk ) {
				if ( is_string( $chunk ) && '' !== trim( $chunk ) ) {
					$clone['innerContent'][ $chunk_idx ] = wp_mem_mcp_blocks_strip_root_id( $chunk, $old_anchor );
					break;
				}
			}
		}
	}

	if ( ! empty( $clone['innerBlocks'] ) && is_array( $clone['innerBlocks'] ) ) {
		$new_inner = array();
		foreach ( $clone['innerBlocks'] as $child ) {
			if ( is_array( $child ) ) {
				$new_inner[] = wp_mem_mcp_blocks_clone_fresh_ids( $child, $seen_ids );
			}
		}
		$clone['innerBlocks'] = $new_inner;
	}

	return $clone;
}

/**
 * Compute the canonical anchor and unambiguous blockRef for a top-level block.
 *
 * @param array<string, mixed> $block Parsed block.
 * @param int                  $index Zero-based top-level index.
 * @return array{blockRef:string,blockId:string,anchor:string}
 */
function wp_mem_mcp_blocks_identity( array $block, int $index ): array {
	$attrs    = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
	$block_id = isset( $attrs['wpMemBlockId'] ) && is_string( $attrs['wpMemBlockId'] )
		? sanitize_html_class( trim( $attrs['wpMemBlockId'] ) )
		: '';
	$anchor   = function_exists( 'wp_mem_feature_27_resolve_block_anchor' )
		? wp_mem_feature_27_resolve_block_anchor( $attrs )
		: ( isset( $attrs['anchor'] ) && is_string( $attrs['anchor'] ) ? sanitize_html_class( trim( $attrs['anchor'] ) ) : '' );

	if ( '' !== $block_id ) {
		$ref = $block_id;
	} elseif ( '' !== $anchor ) {
		$ref = 'anchor:' . $anchor;
	} else {
		$ref = 'pos:' . $index;
	}

	return array(
		'blockRef' => $ref,
		'blockId'  => $block_id,
		'anchor'   => $anchor,
	);
}

/**
 * Resolve an unambiguous blockRef string to its top-level index.
 *
 * Accepts wpMemBlockId, manual anchor, resolved anchor (block-<id>), anchor:<name>, or pos:<index>.
 *
 * @param array<int, array<string, mixed>> $blocks Top-level blocks.
 * @param string                           $ref    Block reference string.
 * @return int|WP_Error
 */
function wp_mem_mcp_blocks_resolve_ref( array $blocks, string $ref ) {
	$ref = trim( $ref );
	if ( '' === $ref ) {
		return new WP_Error(
			'wp_mem_invalid_block_ref',
			__( 'Block reference cannot be empty.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	if ( preg_match( '/^pos:(\d+)$/', $ref, $m ) ) {
		$index = (int) $m[1];
		if ( ! isset( $blocks[ $index ] ) ) {
			return new WP_Error(
				'wp_mem_block_not_found',
				__( 'The specified block position does not exist.', 'wp-mem' ),
				array( 'status' => 404 )
			);
		}
		return $index;
	}

	$anchor_query = '';
	if ( preg_match( '/^anchor:(.+)$/', $ref, $m ) ) {
		$anchor_query = sanitize_html_class( trim( $m[1] ) );
	}

	$matches = array();
	foreach ( $blocks as $index => $block ) {
		$id_info       = wp_mem_mcp_blocks_identity( $block, $index );
		$manual_anchor = isset( $block['attrs']['anchor'] ) && is_string( $block['attrs']['anchor'] )
			? sanitize_html_class( trim( $block['attrs']['anchor'] ) )
			: '';

		if ( '' !== $anchor_query ) {
			if ( $anchor_query === $id_info['anchor'] || ( '' !== $manual_anchor && $anchor_query === $manual_anchor ) ) {
				$matches[] = $index;
			}
			continue;
		}

		if (
			( '' !== $id_info['blockId'] && $ref === $id_info['blockId'] ) ||
			( '' !== $id_info['anchor'] && $ref === $id_info['anchor'] ) ||
			( '' !== $manual_anchor && $ref === $manual_anchor )
		) {
			$matches[] = $index;
		}
	}

	if ( empty( $matches ) ) {
		return new WP_Error(
			'wp_mem_block_not_found',
			__( 'The requested block could not be found.', 'wp-mem' ),
			array( 'status' => 404 )
		);
	}

	if ( count( $matches ) > 1 ) {
		return new WP_Error(
			'wp_mem_ambiguous_block_ref',
			__( 'The block reference matched more than one block.', 'wp-mem' ),
			array( 'status' => 409 )
		);
	}

	return $matches[0];
}

/**
 * Resolve and atomically validate a single blockRef, ordered blockRefs list, or inclusive range.
 *
 * Fails before any mutation if any endpoint or identifier is invalid, duplicate, or out of order.
 *
 * @param array<int, array<string, mixed>> $blocks Top-level blocks.
 * @param array<string, mixed>             $input  Input containing blockRef, blockRefs, or range.
 * @return array<int, int>|WP_Error
 */
function wp_mem_mcp_blocks_resolve_selection( array $blocks, array $input ) {
	$has_single = isset( $input['blockRef'] ) && '' !== trim( (string) $input['blockRef'] );
	$has_list   = isset( $input['blockRefs'] ) && is_array( $input['blockRefs'] ) && ! empty( $input['blockRefs'] );
	$has_range  = isset( $input['range'] ) && is_array( $input['range'] );

	$modes = (int) $has_single + (int) $has_list + (int) $has_range;
	if ( 1 !== $modes ) {
		return new WP_Error(
			'wp_mem_invalid_selection',
			__( 'Provide exactly one of blockRef, blockRefs, or range.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	if ( $has_single ) {
		$idx = wp_mem_mcp_blocks_resolve_ref( $blocks, (string) $input['blockRef'] );
		return is_wp_error( $idx ) ? $idx : array( $idx );
	}

	if ( $has_range ) {
		$start_ref = isset( $input['range']['startBlockRef'] ) ? (string) $input['range']['startBlockRef'] : '';
		$end_ref   = isset( $input['range']['endBlockRef'] ) ? (string) $input['range']['endBlockRef'] : '';
		$start_idx = wp_mem_mcp_blocks_resolve_ref( $blocks, $start_ref );
		if ( is_wp_error( $start_idx ) ) {
			return $start_idx;
		}
		$end_idx = wp_mem_mcp_blocks_resolve_ref( $blocks, $end_ref );
		if ( is_wp_error( $end_idx ) ) {
			return $end_idx;
		}
		if ( $start_idx > $end_idx ) {
			return new WP_Error(
				'wp_mem_invalid_range',
				__( 'Range startBlockRef must precede or equal endBlockRef.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		return range( $start_idx, $end_idx );
	}

	$indices = array();
	$seen    = array();
	foreach ( $input['blockRefs'] as $ref ) {
		$idx = wp_mem_mcp_blocks_resolve_ref( $blocks, (string) $ref );
		if ( is_wp_error( $idx ) ) {
			return $idx;
		}
		if ( isset( $seen[ $idx ] ) ) {
			return new WP_Error(
				'wp_mem_duplicate_selection',
				__( 'Selection contains duplicate block references.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		$seen[ $idx ] = true;
		$indices[]    = $idx;
	}

	return $indices;
}

/**
 * Allowed inline HTML elements shared with wp-mem checklist/callout blocks.
 *
 * @return array<string, array<string, bool>>
 */
function wp_mem_mcp_blocks_allowed_inline_html(): array {
	if ( function_exists( 'wp_mem_feature_5_allowed_inline_html' ) ) {
		return wp_mem_feature_5_allowed_inline_html();
	}
	return array(
		'a'      => array(
			'href'   => true,
			'title'  => true,
			'target' => true,
			'rel'    => true,
		),
		'strong' => array(),
		'b'      => array(),
		'em'     => array(),
		'i'      => array(),
		'code'   => array(),
		'mark'   => array(
			'data-color' => true,
			'class'      => true,
			'style'      => true,
		),
		's'      => array(),
		'del'    => array(),
		'u'      => array(),
		'span'   => array(
			'class' => true,
			'style' => true,
		),
		'br'     => array(),
	);
}

/**
 * Sanitize inline HTML to the workspace's safe inline subset, safe URL protocols,
 * and narrow foreground/background color style allowlist (#5, #6).
 *
 * @param string $html Inline HTML fragment.
 * @return string
 */
function wp_mem_mcp_blocks_sanitize_inline_html( string $html ): string {
	$style_props = static fn(): array => array( 'color', 'background-color' );
	$style_allow = static function ( $allow_css, $css_test_string ): bool {
		if ( $allow_css ) {
			return true;
		}
		return function_exists( 'wp_mem_document_sanitize_color_style' )
			&& '' !== wp_mem_document_sanitize_color_style( (string) $css_test_string );
	};

	add_filter( 'safe_style_css', $style_props, PHP_INT_MAX );
	add_filter( 'safecss_filter_attr_allow_css', $style_allow, PHP_INT_MAX, 2 );
	try {
		$clean = wp_kses( $html, wp_mem_mcp_blocks_allowed_inline_html(), array( 'http', 'https', 'mailto', 'tel' ) );
	} finally {
		remove_filter( 'safe_style_css', $style_props, PHP_INT_MAX );
		remove_filter( 'safecss_filter_attr_allow_css', $style_allow, PHP_INT_MAX );
	}

	if ( class_exists( 'WP_HTML_Tag_Processor' ) && function_exists( 'wp_mem_document_sanitize_color_style' ) ) {
		$processor = new WP_HTML_Tag_Processor( $clean );
		while ( $processor->next_tag() ) {
			$raw_style = $processor->get_attribute( 'style' );
			if ( null === $raw_style ) {
				continue;
			}
			$safe_css = is_string( $raw_style ) ? wp_mem_document_sanitize_color_style( $raw_style ) : '';
			if ( '' !== $safe_css ) {
				$processor->set_attribute( 'style', $safe_css );
			} else {
				$processor->remove_attribute( 'style' );
			}
		}
		$clean = $processor->get_updated_html();
	}

	return $clean;
}

/**
 * Validate an external or relative link URL, rejecting unsafe schemes like javascript: or data:.
 *
 * @param string $raw_url Candidate URL.
 * @return string|WP_Error Validated URL string or WP_Error.
 */
function wp_mem_mcp_blocks_validate_url( string $raw_url ) {
	$url = trim( $raw_url );
	if ( '' === $url ) {
		return new WP_Error( 'wp_mem_unsafe_url', __( 'Link URL cannot be empty.', 'wp-mem' ), array( 'status' => 400 ) );
	}
	if ( preg_match( '/[\x00-\x1F\x7F]/', $url ) ) {
		return new WP_Error( 'wp_mem_unsafe_url', __( 'Link URL contains invalid control characters.', 'wp-mem' ), array( 'status' => 400 ) );
	}

	// Inspect decoded form with whitespace stripped so obfuscated schemes like java&#x09;script: are rejected.
	$decoded_probe = preg_replace( '/\s+/', '', html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	if ( preg_match( '/^(?:javascript|data|vbscript|file):/i', (string) $decoded_probe ) ) {
		return new WP_Error( 'wp_mem_unsafe_url', __( 'Unsafe URL scheme is not allowed.', 'wp-mem' ), array( 'status' => 400 ) );
	}

	if ( str_starts_with( $url, '\\' ) || 1 === preg_match( '#^[/\\\\][/\\\\]#', $url ) ) {
		return new WP_Error( 'wp_mem_unsafe_url', __( 'Protocol-relative URLs are not allowed.', 'wp-mem' ), array( 'status' => 400 ) );
	}
	if ( str_starts_with( $url, '#' ) ) {
		return $url;
	}
	if ( str_starts_with( $url, '/' ) ) {
		return $url;
	}

	$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
	if ( ! is_string( $scheme ) || ! in_array( strtolower( $scheme ), array( 'http', 'https', 'mailto', 'tel' ), true ) ) {
		return new WP_Error( 'wp_mem_unsafe_url', __( 'Only http, https, mailto, tel, or relative workspace URLs are allowed.', 'wp-mem' ), array( 'status' => 400 ) );
	}

	if ( in_array( strtolower( $scheme ), array( 'http', 'https' ), true ) ) {
		if ( 1 !== preg_match( '#^https?://[^/\\\\]#i', $url ) ) {
			return new WP_Error( 'wp_mem_unsafe_url', __( 'HTTP(S) link URL must include a valid host.', 'wp-mem' ), array( 'status' => 400 ) );
		}
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === trim( $host ) ) {
			return new WP_Error( 'wp_mem_unsafe_url', __( 'HTTP(S) link URL must include a valid host.', 'wp-mem' ), array( 'status' => 400 ) );
		}
	}

	$sanitized = esc_url_raw( $url, array( 'http', 'https', 'mailto', 'tel' ) );
	if ( '' === $sanitized ) {
		return new WP_Error( 'wp_mem_unsafe_url', __( 'Link URL is not valid.', 'wp-mem' ), array( 'status' => 400 ) );
	}

	return $sanitized;
}

/**
 * Return the map of active WordPress core/theme/user color palette slugs to CSS color values.
 *
 * @return array<string, string>
 */
function wp_mem_mcp_blocks_palette_map(): array {
	$map = array();
	if ( ! function_exists( 'wp_get_global_settings' ) ) {
		return $map;
	}
	$palette = wp_get_global_settings( array( 'color', 'palette' ) );
	if ( ! is_array( $palette ) ) {
		return $map;
	}
	$collect = static function ( array $entries ) use ( &$map ): void {
		foreach ( $entries as $entry ) {
			if ( is_array( $entry ) && ! empty( $entry['slug'] ) && is_string( $entry['slug'] ) && ! empty( $entry['color'] ) && is_string( $entry['color'] ) ) {
				$slug = sanitize_html_class( strtolower( trim( $entry['slug'] ) ) );
				if ( '' !== $slug ) {
					$map[ $slug ] = trim( $entry['color'] );
				}
			}
		}
	};
	foreach ( array( 'default', 'theme', 'custom' ) as $origin ) {
		if ( isset( $palette[ $origin ] ) && is_array( $palette[ $origin ] ) ) {
			$collect( $palette[ $origin ] );
		}
	}
	if ( empty( $map ) ) {
		$collect( $palette );
	}
	return $map;
}

/**
 * Resolve a color input to either a known WordPress palette slug or a strictly validated CSS color.
 *
 * @param string $raw Candidate palette slug or CSS color value.
 * @return array{slug?:string,color:string}|WP_Error
 */
function wp_mem_mcp_blocks_resolve_color_input( string $raw ) {
	$value = trim( $raw );
	if ( '' === $value ) {
		return new WP_Error(
			'wp_mem_invalid_color',
			__( 'Color cannot be empty.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$palette = wp_mem_mcp_blocks_palette_map();
	$slug    = strtolower( $value );
	if ( isset( $palette[ $slug ] ) ) {
		return array(
			'slug'  => $slug,
			'color' => $palette[ $slug ],
		);
	}

	$safe = function_exists( 'wp_mem_document_is_safe_color_value' )
		? wp_mem_document_is_safe_color_value( $value )
		: (bool) preg_match( '/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/', $value );

	if ( $safe ) {
		return array( 'color' => $value );
	}

	return new WP_Error(
		'wp_mem_invalid_color',
		__( 'Color must be a known WordPress palette slug or a valid hex, rgb/rgba, hsl/hsla, preset variable, or named CSS color.', 'wp-mem' ),
		array( 'status' => 400 )
	);
}

/**
 * Validate a CSS highlight color value.
 *
 * @param string $color Candidate color value.
 * @return string|WP_Error
 */
function wp_mem_mcp_blocks_validate_color( string $color ) {
	$color = trim( $color );
	if ( '' === $color ) {
		return '#fff3a3';
	}
	$resolved = wp_mem_mcp_blocks_resolve_color_input( $color );
	if ( is_wp_error( $resolved ) ) {
		return $resolved;
	}
	return isset( $resolved['slug'] ) ? $resolved['color'] : $resolved['color'];
}

/**
 * Resolve highlight background and foreground styling matching Gutenberg's core/text-color format (#6).
 *
 * @param array<string, mixed> $input Ability input.
 * @return array{class:string,style:string,dataColor:?string}|WP_Error
 */
function wp_mem_mcp_blocks_resolve_highlight_attrs( array $input ) {
	$has_color = isset( $input['color'] ) && '' !== trim( (string) $input['color'] );
	$has_bg    = isset( $input['backgroundColor'] ) && '' !== trim( (string) $input['backgroundColor'] );
	$has_text  = isset( $input['textColor'] ) && '' !== trim( (string) $input['textColor'] );

	if ( $has_color && $has_bg && trim( (string) $input['color'] ) !== trim( (string) $input['backgroundColor'] ) ) {
		return new WP_Error(
			'wp_mem_conflicting_color',
			__( 'Provide either color or backgroundColor, not conflicting values for both.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$raw_bg = $has_bg ? trim( (string) $input['backgroundColor'] ) : ( $has_color ? trim( (string) $input['color'] ) : '' );
	if ( '' === $raw_bg && ! $has_text ) {
		$raw_bg = '#fff3a3';
	}

	$classes    = array( 'has-inline-color' );
	$styles     = array();
	$data_color = null;

	if ( '' !== $raw_bg ) {
		$resolved_bg = wp_mem_mcp_blocks_resolve_color_input( $raw_bg );
		if ( is_wp_error( $resolved_bg ) ) {
			return $resolved_bg;
		}
		$bg_css     = $resolved_bg['color'];
		$styles[]   = 'background-color:' . $bg_css;
		$data_color = $bg_css;
	} else {
		// Gutenberg core/text-color sets transparent background when applying text color only.
		$styles[] = 'background-color:rgba(0, 0, 0, 0)';
	}

	if ( $has_text ) {
		$resolved_fg = wp_mem_mcp_blocks_resolve_color_input( (string) $input['textColor'] );
		if ( is_wp_error( $resolved_fg ) ) {
			return $resolved_fg;
		}
		if ( ! empty( $resolved_fg['slug'] ) ) {
			$classes[] = 'has-' . $resolved_fg['slug'] . '-color';
		} else {
			$styles[] = 'color:' . $resolved_fg['color'];
		}
	}

	return array(
		'class'     => implode( ' ', $classes ),
		'style'     => implode( ';', $styles ),
		'dataColor' => $data_color,
	);
}

/**
 * Extract the exact literal unescaped code text stored inside a core/code block.
 *
 * @param array<string, mixed> $block Parsed core/code block.
 * @return string
 */
function wp_mem_mcp_blocks_extract_code_text( array $block ): string {
	$html = isset( $block['innerHTML'] ) ? (string) $block['innerHTML'] : '';
	if ( preg_match( '/<code\b[^>]*>(.*?)<\/code>/is', $html, $m ) ) {
		$raw = (string) preg_replace( '/<br\s*\/?>/i', "\n", $m[1] );
		$raw = str_replace( array( "\r\n", "\r" ), "\n", $raw );
		return html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
	if ( preg_match( '/<pre\b[^>]*>(.*?)<\/pre>/is', $html, $m ) ) {
		$raw = (string) preg_replace( '/<br\s*\/?>/i', "\n", $m[1] );
		$raw = str_replace( array( "\r\n", "\r" ), "\n", $raw );
		return html_entity_decode( wp_strip_all_tags( $raw ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
	return '';
}

/**
 * Load an HTML fragment into a UTF-8 DOMDocument and return the root wrapper element.
 *
 * @param string $html HTML fragment.
 * @return array{dom:DOMDocument,root:DOMElement}|null
 */
function wp_mem_mcp_blocks_load_dom( string $html ): ?array {
	if ( ! class_exists( 'DOMDocument' ) ) {
		return null;
	}
	$dom = new DOMDocument( '1.0', 'UTF-8' );
	$prev = libxml_use_internal_errors( true );
	$wrapped = '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body><div id="wp-mem-root">' . $html . '</div></body></html>';
	$dom->loadHTML( $wrapped );
	libxml_clear_errors();
	libxml_use_internal_errors( $prev );

	$root = $dom->getElementById( 'wp-mem-root' );
	if ( ! ( $root instanceof DOMElement ) ) {
		return null;
	}
	return array(
		'dom'  => $dom,
		'root' => $root,
	);
}

/**
 * Serialize all child nodes of a DOMElement back to HTML.
 *
 * @param DOMDocument $dom  DOM document.
 * @param DOMElement  $root Wrapper element.
 * @return string
 */
function wp_mem_mcp_blocks_save_dom_children( DOMDocument $dom, DOMElement $root ): string {
	$out = '';
	foreach ( $root->childNodes as $child ) {
		$out .= $dom->saveHTML( $child );
	}
	return $out;
}

/**
 * Parse a Gutenberg core/table block into structured head, body, foot, and caption sections.
 *
 * @param array<string, mixed> $block Parsed core/table block.
 * @return array{head:array<int,array<int,string>>,body:array<int,array<int,string>>,foot:array<int,array<int,string>>,caption:string,rowCount:int,columnCount:int}
 */
function wp_mem_mcp_blocks_parse_table( array $block ): array {
	$result = array(
		'head'        => array(),
		'body'        => array(),
		'foot'        => array(),
		'caption'     => '',
		'rowCount'    => 0,
		'columnCount' => 0,
	);

	$html   = isset( $block['innerHTML'] ) ? (string) $block['innerHTML'] : '';
	$loaded = wp_mem_mcp_blocks_load_dom( $html );
	if ( ! $loaded ) {
		return $result;
	}

	$root = $loaded['root'];
	$xpath = new DOMXPath( $loaded['dom'] );

	$captions = $xpath->query( './/figcaption', $root );
	if ( $captions && $captions->length > 0 ) {
		$result['caption'] = trim( (string) $captions->item( 0 )->textContent );
	}

	$extract_rows = static function ( string $section_tag ) use ( $xpath, $root ): array {
		$rows  = array();
		$nodes = $xpath->query( './/table/' . $section_tag . '/tr', $root );
		if ( ! $nodes ) {
			return $rows;
		}
		foreach ( $nodes as $tr ) {
			$cells = array();
			foreach ( $tr->childNodes as $cell ) {
				if ( $cell instanceof DOMElement && in_array( strtolower( $cell->tagName ), array( 'th', 'td' ), true ) ) {
					$cells[] = (string) $cell->textContent;
				}
			}
			$rows[] = $cells;
		}
		return $rows;
	};

	$result['head'] = $extract_rows( 'thead' );
	$result['body'] = $extract_rows( 'tbody' );
	$result['foot'] = $extract_rows( 'tfoot' );

	// Handle tables without an explicit tbody wrapper.
	if ( empty( $result['body'] ) ) {
		$direct_trs = $xpath->query( './/table/tr', $root );
		if ( $direct_trs && $direct_trs->length > 0 ) {
			foreach ( $direct_trs as $tr ) {
				$cells = array();
				foreach ( $tr->childNodes as $cell ) {
					if ( $cell instanceof DOMElement && in_array( strtolower( $cell->tagName ), array( 'th', 'td' ), true ) ) {
						$cells[] = (string) $cell->textContent;
					}
				}
				$result['body'][] = $cells;
			}
		}
	}

	$result['rowCount'] = count( $result['body'] );
	foreach ( array_merge( $result['head'], $result['body'], $result['foot'] ) as $row ) {
		if ( count( $row ) > $result['columnCount'] ) {
			$result['columnCount'] = count( $row );
		}
	}

	return $result;
}

/**
 * Extract readable plain text from any parsed block.
 *
 * @param array<string, mixed> $block Parsed block.
 * @return string
 */
function wp_mem_mcp_blocks_extract_text( array $block ): string {
	$name  = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
	$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();

	if ( 'core/code' === $name ) {
		return wp_mem_mcp_blocks_extract_code_text( $block );
	}

	if ( 'wp-mem/checklist' === $name ) {
		$items = isset( $attrs['items'] ) && is_array( $attrs['items'] ) ? $attrs['items'] : array();
		$lines = array();
		foreach ( $items as $item ) {
			if ( is_array( $item ) ) {
				$lines[] = html_entity_decode( wp_strip_all_tags( (string) ( $item['text'] ?? '' ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
		}
		return implode( "\n", $lines );
	}

	if ( 'wp-mem/callout' === $name ) {
		$parts = array();
		if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			foreach ( $block['innerBlocks'] as $child ) {
				if ( is_array( $child ) ) {
					$child_text = wp_mem_mcp_blocks_extract_text( $child );
					if ( '' !== $child_text ) {
						$parts[] = $child_text;
					}
				}
			}
		}
		if ( empty( $parts ) ) {
			$raw = trim( (string) ( $block['innerHTML'] ?? '' ) );
			if ( '' === $raw && isset( $attrs['text'] ) ) {
				$raw = (string) $attrs['text'];
			}
			$legacy = trim( html_entity_decode( wp_strip_all_tags( $raw ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			if ( '' !== $legacy ) {
				$parts[] = $legacy;
			}
		}
		if ( isset( $attrs['citation'] ) && is_string( $attrs['citation'] ) && '' !== trim( $attrs['citation'] ) ) {
			$cite = trim( html_entity_decode( wp_strip_all_tags( $attrs['citation'] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			if ( '' !== $cite ) {
				$parts[] = $cite;
			}
		}
		return implode( "\n", $parts );
	}

	if ( 'core/navigation-link' === $name ) {
		return (string) ( $attrs['label'] ?? '' );
	}

	if ( 'core/table' === $name ) {
		$table = wp_mem_mcp_blocks_parse_table( $block );
		$lines = array();
		foreach ( array_merge( $table['head'], $table['body'], $table['foot'] ) as $row ) {
			$lines[] = implode( ' | ', $row );
		}
		return implode( "\n", $lines );
	}

	$parts = array();
	$own   = trim( html_entity_decode( wp_strip_all_tags( (string) ( $block['innerHTML'] ?? '' ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	if ( '' !== $own ) {
		$parts[] = $own;
	}
	if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
		foreach ( $block['innerBlocks'] as $child ) {
			if ( is_array( $child ) ) {
				$child_text = wp_mem_mcp_blocks_extract_text( $child );
				if ( '' !== $child_text ) {
					$parts[] = $child_text;
				}
			}
		}
	}

	return implode( "\n", $parts );
}

/**
 * Extract structured details (summary, items, links, table, etc.) for a block's attrs payload.
 *
 * @param array<string, mixed> $block Parsed block.
 * @return array<string, mixed>
 */
function wp_mem_mcp_blocks_structured_attrs( array $block ): array {
	$name  = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
	$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
	$out   = array();

	if ( isset( $attrs['anchor'] ) && is_string( $attrs['anchor'] ) && '' !== $attrs['anchor'] ) {
		$out['anchor'] = $attrs['anchor'];
	}

	switch ( $name ) {
		case 'core/heading':
			$level = isset( $attrs['level'] ) ? (int) $attrs['level'] : 2;
			if ( preg_match( '/<h([1-6])\b/i', (string) ( $block['innerHTML'] ?? '' ), $m ) ) {
				$level = (int) $m[1];
			}
			$out['level'] = $level;
			break;

		case 'core/list':
			$ordered = ! empty( $attrs['ordered'] ) || false !== stripos( (string) ( $block['innerHTML'] ?? '' ), '<ol' );
			$out['ordered'] = $ordered;
			$out['items']   = wp_mem_mcp_blocks_extract_list_items_text( $block );
			break;

		case 'wp-mem/checklist':
			$items = array();
			$raw   = isset( $attrs['items'] ) && is_array( $attrs['items'] ) ? $attrs['items'] : array();
			foreach ( $raw as $idx => $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$item_id  = isset( $item['id'] ) && '' !== (string) $item['id'] ? (string) $item['id'] : 'item-' . ( $idx + 1 );
				$raw_html = isset( $item['text'] ) ? (string) $item['text'] : '';
				$entry    = array(
					'id'      => $item_id,
					'text'    => html_entity_decode( wp_strip_all_tags( $raw_html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
					'html'    => wp_mem_mcp_blocks_sanitize_inline_html( $raw_html ),
					'checked' => ! empty( $item['checked'] ),
				);
				$depth = isset( $item['depth'] ) ? max( 0, min( 5, (int) $item['depth'] ) ) : 0;
				if ( $depth > 0 ) {
					$entry['depth'] = $depth;
					if ( ! empty( $item['listOrdered'] ) ) {
						$entry['listOrdered'] = true;
					}
				}
				$items[] = $entry;
			}
			$out['items'] = $items;
			if ( ! empty( $attrs['ordered'] ) ) {
				$out['ordered'] = true;
			}
			break;

		case 'wp-mem/callout':
			$tones       = function_exists( 'wp_mem_feature_5_callout_tones' ) ? wp_mem_feature_5_callout_tones() : array();
			$tone        = isset( $attrs['tone'] ) && is_string( $attrs['tone'] ) && isset( $tones[ $attrs['tone'] ] ) ? $attrs['tone'] : 'info';
			$icon        = isset( $attrs['icon'] ) && is_string( $attrs['icon'] ) && '' !== $attrs['icon'] ? $attrs['icon'] : ( $tones[ $tone ]['icon'] ?? 'info' );
			$out['tone'] = $tone;
			$out['icon'] = $icon;
			if ( isset( $attrs['citation'] ) && is_string( $attrs['citation'] ) && '' !== trim( $attrs['citation'] ) ) {
				$out['citation']     = trim( html_entity_decode( wp_strip_all_tags( $attrs['citation'] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				$out['citationHtml'] = wp_mem_mcp_blocks_sanitize_inline_html( $attrs['citation'] );
			}
			if ( ! empty( $attrs['backgroundColor'] ) && is_string( $attrs['backgroundColor'] ) ) {
				$out['backgroundColor'] = $attrs['backgroundColor'];
			} elseif ( ! empty( $attrs['style']['color']['background'] ) && is_string( $attrs['style']['color']['background'] ) ) {
				$out['backgroundColor'] = $attrs['style']['color']['background'];
			}
			if ( ! empty( $attrs['textColor'] ) && is_string( $attrs['textColor'] ) ) {
				$out['textColor'] = $attrs['textColor'];
			} elseif ( ! empty( $attrs['style']['color']['text'] ) && is_string( $attrs['style']['color']['text'] ) ) {
				$out['textColor'] = $attrs['style']['color']['text'];
			}
			break;

		case 'core/details':
			$html       = (string) ( $block['innerHTML'] ?? '' );
			$summary    = '';
			if ( preg_match( '/<summary\b[^>]*>(.*?)<\/summary>/is', $html, $m ) ) {
				$summary = trim( html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			}
			$out['summary'] = $summary;
			$out['open']    = ! empty( $attrs['showContent'] ) || (bool) preg_match( '/<details\b[^>]*\bopen\b/i', $html );
			break;

		case 'core/quote':
			$html = (string) ( $block['innerHTML'] ?? '' );
			if ( preg_match( '/<cite\b[^>]*>(.*?)<\/cite>/is', $html, $m ) ) {
				$out['citation'] = trim( html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			}
			break;

		case 'core/code':
			$out['code'] = wp_mem_mcp_blocks_extract_code_text( $block );
			break;

		case 'core/table':
			$out['table'] = wp_mem_mcp_blocks_parse_table( $block );
			break;

		case 'core/navigation':
			$refs = array();
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				foreach ( $block['innerBlocks'] as $child ) {
					if ( is_array( $child ) && 'core/navigation-link' === ( $child['blockName'] ?? '' ) ) {
						$c_attrs     = is_array( $child['attrs'] ?? null ) ? $child['attrs'] : array();
						$target_id   = isset( $c_attrs['id'] ) ? absint( $c_attrs['id'] ) : 0;
						$saved_label = (string) ( $c_attrs['label'] ?? '' );
						$saved_url   = (string) ( $c_attrs['url'] ?? '' );

						if ( $target_id <= 0 && '' !== $saved_url && function_exists( 'wp_mem_feature_25_resolve_url_to_page_info' ) ) {
							$url_info = wp_mem_feature_25_resolve_url_to_page_info( $saved_url );
							if ( $url_info['is_internal_page'] ) {
								$target_id = $url_info['page_id'];
							}
						}

						if ( ( $target_id > 0 || 'page' === ( $c_attrs['type'] ?? '' ) ) && function_exists( 'wp_mem_feature_25_resolve_reference' ) ) {
							$resolved = wp_mem_feature_25_resolve_reference(
								$target_id,
								$saved_label,
								$saved_url,
								'page-link',
								get_current_user_id(),
								! empty( $c_attrs['metadata']['wpMemDefaultLabel'] )
							);
							if ( ! $resolved['visible'] ) {
								continue;
							}
							$refs[] = array(
								'kind'         => 'page-link',
								'targetPageId' => $resolved['target_id'],
								'label'        => $resolved['label'],
								'url'          => $resolved['url'],
							);
							continue;
						}

						$refs[] = array(
							'kind'         => 'page-link',
							'targetPageId' => $target_id,
							'label'        => $saved_label,
							'url'          => $saved_url,
						);
					}
				}
			}
			$out['references'] = $refs;
			break;

		case 'core/buttons':
			$refs = array();
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				foreach ( $block['innerBlocks'] as $child ) {
					if ( is_array( $child ) && 'core/button' === ( $child['blockName'] ?? '' ) ) {
						$c_attrs = is_array( $child['attrs'] ?? null ) ? $child['attrs'] : array();
						$c_html  = (string) ( $child['innerHTML'] ?? '' );
						$href    = '';
						$label   = trim( html_entity_decode( wp_strip_all_tags( $c_html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
						if ( preg_match( '/<a\b[^>]*\bhref\s*=\s*"([^"]*)"/i', $c_html, $m ) ) {
							$href = html_entity_decode( $m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
						}

						$is_internal_page = false;
						$target_id        = 0;
						if ( isset( $c_attrs['metadata']['wpMemTargetPageId'] ) && is_numeric( $c_attrs['metadata']['wpMemTargetPageId'] ) ) {
							$is_internal_page = true;
							$target_id        = absint( $c_attrs['metadata']['wpMemTargetPageId'] );
						} elseif ( '' !== $href && function_exists( 'wp_mem_feature_25_resolve_url_to_page_info' ) ) {
							$url_info = wp_mem_feature_25_resolve_url_to_page_info( $href );
							if ( $url_info['is_internal_page'] ) {
								$is_internal_page = true;
								$target_id        = $url_info['page_id'];
							}
						} elseif ( '' !== $href && function_exists( 'wp_mem_feature_26_resolve_internal_url_to_page_id' ) ) {
							$target_id        = wp_mem_feature_26_resolve_internal_url_to_page_id( $href );
							$is_internal_page = $target_id > 0;
						}

						if ( $is_internal_page && function_exists( 'wp_mem_feature_25_resolve_reference' ) ) {
							$resolved = wp_mem_feature_25_resolve_reference(
								$target_id,
								$label,
								$href,
								'button',
								get_current_user_id(),
								! empty( $c_attrs['metadata']['wpMemDefaultLabel'] )
							);
							if ( ! $resolved['visible'] ) {
								continue;
							}
							$refs[] = array(
								'kind'         => 'button',
								'targetPageId' => $resolved['target_id'],
								'label'        => $resolved['label'],
								'url'          => $resolved['url'],
							);
							continue;
						}

						$refs[] = array(
							'kind'         => 'button',
							'targetPageId' => $target_id,
							'label'        => $label,
							'url'          => $href,
						);
					}
				}
			}
			$out['references'] = $refs;
			break;
	}

	return $out;
}

/**
 * Extract plain-text list items from either modern core/list-item innerBlocks or legacy HTML.
 *
 * @param array<string, mixed> $block Parsed core/list block.
 * @return array<int, string>
 */
function wp_mem_mcp_blocks_extract_list_items_text( array $block ): array {
	$html_items = wp_mem_mcp_blocks_extract_list_items_html( $block );
	return array_map(
		static fn( string $item_html ): string => trim( html_entity_decode( wp_strip_all_tags( $item_html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ),
		$html_items
	);
}

/**
 * Recursively extract structured list entries (HTML text, nesting depth, and sublist ordered flag)
 * from modern nested core/list blocks or legacy nested <ul>/<ol> HTML (#10).
 *
 * @param array<string, mixed> $block          Parsed core/list block.
 * @param int                  $depth          Current nesting depth.
 * @param bool|null            $parent_ordered Whether the enclosing list is ordered.
 * @return array<int, array{text:string,depth:int,listOrdered:bool}>
 */
function wp_mem_mcp_blocks_extract_list_entries( array $block, int $depth = 0, ?bool $parent_ordered = null ): array {
	$attrs   = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
	$ordered = null !== $parent_ordered
		? $parent_ordered
		: ( ! empty( $attrs['ordered'] ) || false !== stripos( (string) ( $block['innerHTML'] ?? '' ), '<ol' ) );
	$entries = array();
	$depth   = max( 0, min( 5, $depth ) );

	if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
		foreach ( $block['innerBlocks'] as $child ) {
			if ( ! is_array( $child ) ) {
				continue;
			}
			$child_name = (string) ( $child['blockName'] ?? '' );
			if ( 'core/list-item' === $child_name ) {
				$raw  = (string) ( $child['innerHTML'] ?? '' );
				$html = preg_match( '/<li\b[^>]*>(.*)<\/li>/is', $raw, $m )
					? wp_mem_mcp_blocks_sanitize_inline_html( $m[1] )
					: wp_mem_mcp_blocks_sanitize_inline_html( $raw );
				$entries[] = array(
					'text'        => $html,
					'depth'       => $depth,
					'listOrdered' => $depth > 0 && $ordered,
				);
				if ( ! empty( $child['innerBlocks'] ) && is_array( $child['innerBlocks'] ) ) {
					foreach ( $child['innerBlocks'] as $nested ) {
						if ( is_array( $nested ) && 'core/list' === ( $nested['blockName'] ?? '' ) ) {
							$nested_ordered = ! empty( $nested['attrs']['ordered'] )
								|| false !== stripos( (string) ( $nested['innerHTML'] ?? '' ), '<ol' );
							$entries        = array_merge(
								$entries,
								wp_mem_mcp_blocks_extract_list_entries( $nested, $depth + 1, $nested_ordered )
							);
						}
					}
				}
			} elseif ( 'core/list' === $child_name ) {
				$nested_ordered = ! empty( $child['attrs']['ordered'] )
					|| false !== stripos( (string) ( $child['innerHTML'] ?? '' ), '<ol' );
				$entries        = array_merge(
					$entries,
					wp_mem_mcp_blocks_extract_list_entries( $child, $depth, $nested_ordered )
				);
			}
		}
		if ( ! empty( $entries ) ) {
			return $entries;
		}
	}

	// Legacy HTML list fallback (including nested <ul>/<ol>).
	$raw_html = (string) ( $block['innerHTML'] ?? '' );
	$loaded   = wp_mem_mcp_blocks_load_dom( $raw_html );
	if ( $loaded ) {
		$dom       = $loaded['dom'];
		$walk_list = null;
		$walk_list = static function ( DOMElement $list_el, int $cur_depth, bool $cur_ordered ) use ( &$walk_list, &$entries, $dom ): void {
			$cur_depth = max( 0, min( 5, $cur_depth ) );
			foreach ( $list_el->childNodes as $li ) {
				if ( ! ( $li instanceof DOMElement ) || 'li' !== strtolower( $li->tagName ) ) {
					continue;
				}
				$own_html     = '';
				$nested_lists = array();
				foreach ( $li->childNodes as $part ) {
					if ( $part instanceof DOMElement && in_array( strtolower( $part->tagName ), array( 'ul', 'ol' ), true ) ) {
						$nested_lists[] = $part;
					} else {
						$own_html .= $dom->saveHTML( $part );
					}
				}
				$entries[] = array(
					'text'        => wp_mem_mcp_blocks_sanitize_inline_html( trim( $own_html ) ),
					'depth'       => $cur_depth,
					'listOrdered' => $cur_depth > 0 && $cur_ordered,
				);
				foreach ( $nested_lists as $sub ) {
					$walk_list( $sub, $cur_depth + 1, 'ol' === strtolower( $sub->tagName ) );
				}
			}
		};
		foreach ( $loaded['root']->childNodes as $child_node ) {
			if ( $child_node instanceof DOMElement && in_array( strtolower( $child_node->tagName ), array( 'ul', 'ol' ), true ) ) {
				$walk_list( $child_node, $depth, 'ol' === strtolower( $child_node->tagName ) );
			}
		}
		if ( ! empty( $entries ) ) {
			return $entries;
		}
	}

	if ( preg_match_all( '/<li\b[^>]*>(.*?)<\/li>/is', $raw_html, $matches ) ) {
		foreach ( $matches[1] as $li_inner ) {
			$entries[] = array(
				'text'        => wp_mem_mcp_blocks_sanitize_inline_html( $li_inner ),
				'depth'       => $depth,
				'listOrdered' => $depth > 0 && $ordered,
			);
		}
	}

	return $entries;
}

/**
 * Extract inner HTML strings for each list item inside a core/list block.
 *
 * @param array<string, mixed> $block Parsed core/list block.
 * @return array<int, string>
 */
function wp_mem_mcp_blocks_extract_list_items_html( array $block ): array {
	return array_column( wp_mem_mcp_blocks_extract_list_entries( $block ), 'text' );
}

/**
 * Summarize a nested inner block for read responses.
 *
 * @param array<string, mixed> $block Parsed nested block.
 * @param int                  $index Index within parent.
 * @return array<string, mixed>
 */
function wp_mem_mcp_blocks_summarize_inner( array $block, int $index ): array {
	$id_info = wp_mem_mcp_blocks_identity( $block, $index );
	$children = array();
	if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
		foreach ( $block['innerBlocks'] as $c_idx => $child ) {
			if ( is_array( $child ) ) {
				$children[] = wp_mem_mcp_blocks_summarize_inner( $child, $c_idx );
			}
		}
	}
	return array(
		'blockName'   => (string) ( $block['blockName'] ?? 'core/freeform' ),
		'blockId'     => $id_info['blockId'],
		'anchor'      => $id_info['anchor'],
		'text'        => wp_mem_mcp_blocks_extract_text( $block ),
		'innerHtml'   => trim( (string) ( $block['innerHTML'] ?? '' ) ),
		'innerBlocks' => $children,
	);
}

/**
 * Build a structured summary of a top-level block for MCP responses.
 *
 * @param array<string, mixed> $block          Parsed top-level block.
 * @param int                  $index          Zero-based index in document.
 * @param WP_Post              $post           Owning document.
 * @param bool                 $include_markup Whether to include serialized Gutenberg markup.
 * @return array<string, mixed>
 */
function wp_mem_mcp_blocks_summarize( array $block, int $index, WP_Post $post, bool $include_markup = true ): array {
	$id_info   = wp_mem_mcp_blocks_identity( $block, $index );
	$permalink = '';
	if ( 'publish' === $post->post_status || ( function_exists( 'wp_mem_document_can_edit' ) && wp_mem_document_can_edit( $post ) ) ) {
		$permalink = (string) get_permalink( $post );
	}
	$deep_link = ( '' !== $permalink && '' !== $id_info['anchor'] ) ? $permalink . '#' . $id_info['anchor'] : '';

	$children = array();
	if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
		foreach ( $block['innerBlocks'] as $c_idx => $child ) {
			if ( is_array( $child ) ) {
				$children[] = wp_mem_mcp_blocks_summarize_inner( $child, $c_idx );
			}
		}
	}

	$structured_attrs = wp_mem_mcp_blocks_structured_attrs( $block );

	return array(
		'index'       => $index,
		'blockRef'    => $id_info['blockRef'],
		'blockId'     => $id_info['blockId'],
		'anchor'      => $id_info['anchor'],
		'deepLink'    => $deep_link,
		'blockName'   => (string) ( $block['blockName'] ?? 'core/freeform' ),
		'text'        => wp_mem_mcp_blocks_extract_text( $block ),
		'innerHtml'   => trim( (string) ( $block['innerHTML'] ?? '' ) ),
		'attrs'       => empty( $structured_attrs ) ? (object) array() : $structured_attrs,
		'nestedCount' => count( $children ),
		'innerBlocks' => $children,
		'markup'      => $include_markup ? serialize_block( $block ) : '',
	);
}

/**
 * Summarize all top-level blocks of a document.
 *
 * @param WP_Post $post           Document post.
 * @param bool    $include_markup Whether to include serialized block markup.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_mcp_blocks_summarize_all( WP_Post $post, bool $include_markup = true ): array {
	$blocks = wp_mem_mcp_blocks_parse_top_level( (string) $post->post_content );
	$out    = array();
	foreach ( $blocks as $idx => $block ) {
		$out[] = wp_mem_mcp_blocks_summarize( $block, $idx, $post, $include_markup );
	}
	return $out;
}

/**
 * Build an id="..." attribute snippet if a manual anchor is set.
 *
 * @param array<string, mixed> $attrs Block attributes.
 * @return string
 */
function wp_mem_mcp_blocks_id_attr( array $attrs ): string {
	if ( ! empty( $attrs['anchor'] ) && is_string( $attrs['anchor'] ) ) {
		$anchor = sanitize_html_class( trim( $attrs['anchor'] ) );
		if ( '' !== $anchor ) {
			return ' id="' . esc_attr( $anchor ) . '"';
		}
	}
	return '';
}

/**
 * Build a Gutenberg core/paragraph block array.
 *
 * @param string               $inner_html Sanitized inline HTML.
 * @param array<string, mixed> $attrs      Optional block attributes.
 * @return array<string, mixed>
 */
function wp_mem_mcp_blocks_build_paragraph( string $inner_html, array $attrs = array() ): array {
	$html = '<p' . wp_mem_mcp_blocks_id_attr( $attrs ) . '>' . $inner_html . '</p>';
	return array(
		'blockName'    => 'core/paragraph',
		'attrs'        => $attrs,
		'innerBlocks'  => array(),
		'innerHTML'    => $html,
		'innerContent' => array( $html ),
	);
}

/**
 * Build a Gutenberg core/heading block array.
 *
 * @param string               $inner_html Sanitized inline HTML.
 * @param int                  $level      Heading level 1-6.
 * @param array<string, mixed> $attrs      Optional block attributes.
 * @return array<string, mixed>
 */
function wp_mem_mcp_blocks_build_heading( string $inner_html, int $level = 2, array $attrs = array() ): array {
	$level = max( 1, min( 6, $level ) );
	if ( 2 === $level ) {
		unset( $attrs['level'] );
	} else {
		$attrs['level'] = $level;
	}
	$html = '<h' . $level . ' class="wp-block-heading"' . wp_mem_mcp_blocks_id_attr( $attrs ) . '>' . $inner_html . '</h' . $level . '>';
	return array(
		'blockName'    => 'core/heading',
		'attrs'        => $attrs,
		'innerBlocks'  => array(),
		'innerHTML'    => $html,
		'innerContent' => array( $html ),
	);
}

/**
 * Build a Gutenberg core/list block with core/list-item inner blocks.
 *
 * @param array<int, string>   $items_html Sanitized inline HTML for each item.
 * @param bool                 $ordered    Whether ordered (<ol>).
 * @param array<string, mixed> $attrs      Optional block attributes.
 * @return array<string, mixed>
 */
function wp_mem_mcp_blocks_build_list( array $items_html, bool $ordered = false, array $attrs = array() ): array {
	if ( empty( $items_html ) ) {
		$items_html = array( '' );
	}
	if ( $ordered ) {
		$attrs['ordered'] = true;
	} else {
		unset( $attrs['ordered'] );
	}
	$tag          = $ordered ? 'ol' : 'ul';
	$open         = '<' . $tag . ' class="wp-block-list"' . wp_mem_mcp_blocks_id_attr( $attrs ) . '>';
	$close        = '</' . $tag . '>';
	$inner_blocks = array();
	$inner_content = array( $open );

	foreach ( $items_html as $item_html ) {
		$li             = '<li>' . $item_html . '</li>';
		$inner_blocks[] = array(
			'blockName'    => 'core/list-item',
			'attrs'        => array(),
			'innerBlocks'  => array(),
			'innerHTML'    => $li,
			'innerContent' => array( $li ),
		);
		$inner_content[] = null;
	}
	$inner_content[] = $close;

	return array(
		'blockName'    => 'core/list',
		'attrs'        => $attrs,
		'innerBlocks'  => $inner_blocks,
		'innerHTML'    => $open . $close,
		'innerContent' => $inner_content,
	);
}

/**
 * Build a Gutenberg core/list block tree from depth-annotated entries, preserving
 * nested sublists, per-level ordered flags, and safe inline HTML (#10).
 *
 * @param array<int, array{text:string,depth?:int,listOrdered?:bool}> $entries      List entries.
 * @param bool                                                        $root_ordered Whether root list is ordered.
 * @param array<string, mixed>                                        $attrs        Optional root block attributes.
 * @return array<string, mixed>
 */
function wp_mem_mcp_blocks_build_list_from_entries( array $entries, bool $root_ordered = false, array $attrs = array() ): array {
	if ( empty( $entries ) ) {
		return wp_mem_mcp_blocks_build_list( array( '' ), $root_ordered, $attrs );
	}

	// Build a tree of nodes clamped to valid nesting depths.
	$roots      = array();
	$stack      = array();
	$prev_depth = 0;

	foreach ( $entries as $idx => $entry ) {
		$raw_depth = isset( $entry['depth'] ) ? (int) $entry['depth'] : 0;
		$depth     = max( 0, min( 5, $raw_depth ) );
		if ( 0 === $idx ) {
			$depth = 0;
		} elseif ( $depth > $prev_depth + 1 ) {
			$depth = $prev_depth + 1;
		}
		$prev_depth = $depth;

		$node = array(
			'text'        => wp_mem_mcp_blocks_sanitize_inline_html( (string) ( $entry['text'] ?? '' ) ),
			'listOrdered' => ! empty( $entry['listOrdered'] ),
			'children'    => array(),
		);

		while ( count( $stack ) > $depth ) {
			array_pop( $stack );
		}
		if ( empty( $stack ) ) {
			$roots[] = $node;
			$stack[] = &$roots[ count( $roots ) - 1 ];
		} else {
			$parent               = &$stack[ count( $stack ) - 1 ];
			$parent['children'][] = $node;
			$child_idx            = count( $parent['children'] ) - 1;
			$stack[]              = &$parent['children'][ $child_idx ];
			unset( $parent );
		}
	}
	unset( $stack );

	$build_list = null;
	$build_list = static function ( array $nodes, bool $ordered, array $list_attrs ) use ( &$build_list ): array {
		if ( $ordered ) {
			$list_attrs['ordered'] = true;
		} else {
			unset( $list_attrs['ordered'] );
		}
		$tag           = $ordered ? 'ol' : 'ul';
		$open          = '<' . $tag . ' class="wp-block-list"' . wp_mem_mcp_blocks_id_attr( $list_attrs ) . '>';
		$close         = '</' . $tag . '>';
		$inner_blocks  = array();
		$inner_content = array( $open );

		foreach ( $nodes as $node ) {
			if ( ! empty( $node['children'] ) ) {
				$child_ordered = ! empty( $node['children'][0]['listOrdered'] );
				$sub_list      = $build_list( $node['children'], $child_ordered, array() );
				$inner_blocks[] = array(
					'blockName'    => 'core/list-item',
					'attrs'        => array(),
					'innerBlocks'  => array( $sub_list ),
					'innerHTML'    => '<li>' . $node['text'] . '</li>',
					'innerContent' => array( '<li>' . $node['text'], null, '</li>' ),
				);
			} else {
				$li             = '<li>' . $node['text'] . '</li>';
				$inner_blocks[] = array(
					'blockName'    => 'core/list-item',
					'attrs'        => array(),
					'innerBlocks'  => array(),
					'innerHTML'    => $li,
					'innerContent' => array( $li ),
				);
			}
			$inner_content[] = null;
		}
		$inner_content[] = $close;

		return array(
			'blockName'    => 'core/list',
			'attrs'        => $list_attrs,
			'innerBlocks'  => $inner_blocks,
			'innerHTML'    => $open . $close,
			'innerContent' => $inner_content,
		);
	};

	return $build_list( $roots, $root_ordered, $attrs );
}

/**
 * Build a wp-mem/checklist dynamic block array.
 *
 * @param array<int, array{id?:string,text:string,checked?:bool,depth?:int,listOrdered?:bool}> $items Checklist items (text already safe HTML).
 * @param array<string, mixed>                                                                 $attrs Optional block attributes.
 * @return array<string, mixed>
 */
function wp_mem_mcp_blocks_build_checklist( array $items, array $attrs = array() ): array {
	$normalized = array();
	$used_ids   = array();
	$counter    = 1;
	$prev_depth = 0;

	foreach ( $items as $item ) {
		$candidate = isset( $item['id'] ) && is_string( $item['id'] ) ? sanitize_key( $item['id'] ) : '';
		if ( '' === $candidate || isset( $used_ids[ $candidate ] ) ) {
			do {
				$candidate = 't' . $counter;
				++$counter;
			} while ( isset( $used_ids[ $candidate ] ) );
		}
		$used_ids[ $candidate ] = true;

		$raw_depth = isset( $item['depth'] ) ? (int) $item['depth'] : 0;
		$depth     = max( 0, min( 5, $raw_depth ) );
		if ( empty( $normalized ) ) {
			$depth = 0;
		} elseif ( $depth > $prev_depth + 1 ) {
			$depth = $prev_depth + 1;
		}
		$prev_depth = $depth;

		$entry = array(
			'id'      => $candidate,
			'text'    => wp_mem_mcp_blocks_sanitize_inline_html( (string) ( $item['text'] ?? '' ) ),
			'checked' => ! empty( $item['checked'] ),
		);
		if ( $depth > 0 ) {
			$entry['depth'] = $depth;
			if ( ! empty( $item['listOrdered'] ) ) {
				$entry['listOrdered'] = true;
			}
		}
		$normalized[] = $entry;
	}

	if ( empty( $normalized ) ) {
		$normalized[] = array(
			'id'      => 't1',
			'text'    => '',
			'checked' => false,
		);
	}

	$attrs['items'] = $normalized;
	if ( empty( $attrs['ordered'] ) ) {
		unset( $attrs['ordered'] );
	} else {
		$attrs['ordered'] = true;
	}
	return array(
		'blockName'    => 'wp-mem/checklist',
		'attrs'        => $attrs,
		'innerBlocks'  => array(),
		'innerHTML'    => '',
		'innerContent' => array(),
	);
}

/**
 * Build a Gutenberg core/details toggle block with nested paragraph inner blocks.
 *
 * @param string               $summary         Plain summary text.
 * @param array<int, string>   $body_paragraphs Plain text lines/paragraphs for toggle body.
 * @param bool                 $open            Whether initially expanded.
 * @param array<string, mixed> $attrs           Optional block attributes.
 * @return array<string, mixed>
 */
function wp_mem_mcp_blocks_build_details( string $summary, array $body_paragraphs, bool $open = false, array $attrs = array() ): array {
	if ( $open ) {
		$attrs['showContent'] = true;
	} else {
		unset( $attrs['showContent'] );
	}

	$open_attr     = $open ? ' open' : '';
	$open_tag      = '<details class="wp-block-details"' . $open_attr . wp_mem_mcp_blocks_id_attr( $attrs ) . '><summary>' . esc_html( $summary ) . '</summary>';
	$close_tag     = '</details>';
	$inner_blocks  = array();
	$inner_content = array( $open_tag );

	if ( empty( $body_paragraphs ) ) {
		$body_paragraphs = array( '' );
	}
	foreach ( $body_paragraphs as $para_text ) {
		$inner_blocks[]  = wp_mem_mcp_blocks_build_paragraph( esc_html( (string) $para_text ) );
		$inner_content[] = null;
	}
	$inner_content[] = $close_tag;

	return array(
		'blockName'    => 'core/details',
		'attrs'        => $attrs,
		'innerBlocks'  => $inner_blocks,
		'innerHTML'    => $open_tag . $close_tag,
		'innerContent' => $inner_content,
	);
}

/**
 * Build a Gutenberg core/quote block with inner blocks and optional citation.
 *
 * @param array<int, string|array<string, mixed>> $paragraphs_or_blocks Sanitized inline HTML paragraphs or parsed blocks.
 * @param string                                  $citation             Optional citation text (escaped unless $citation_is_html is true).
 * @param array<string, mixed>                    $attrs                Optional block attributes.
 * @param bool                                    $citation_is_html     Whether $citation is already sanitized inline HTML.
 * @return array<string, mixed>
 */
function wp_mem_mcp_blocks_build_quote( array $paragraphs_or_blocks, string $citation = '', array $attrs = array(), bool $citation_is_html = false ): array {
	if ( empty( $paragraphs_or_blocks ) ) {
		$paragraphs_or_blocks = array( '' );
	}

	$safe_cite     = '' !== trim( $citation )
		? ( $citation_is_html ? wp_mem_mcp_blocks_sanitize_inline_html( $citation ) : esc_html( $citation ) )
		: '';
	$open_tag      = '<blockquote class="wp-block-quote"' . wp_mem_mcp_blocks_id_attr( $attrs ) . '>';
	$close_tag     = ( '' !== trim( $safe_cite ) ? '<cite>' . $safe_cite . '</cite>' : '' ) . '</blockquote>';
	$inner_blocks  = array();
	$inner_content = array( $open_tag );

	foreach ( $paragraphs_or_blocks as $entry ) {
		if ( is_array( $entry ) && isset( $entry['blockName'] ) ) {
			$inner_blocks[] = $entry;
		} else {
			$inner_blocks[] = wp_mem_mcp_blocks_build_paragraph( (string) $entry );
		}
		$inner_content[] = null;
	}
	$inner_content[] = $close_tag;

	return array(
		'blockName'    => 'core/quote',
		'attrs'        => $attrs,
		'innerBlocks'  => $inner_blocks,
		'innerHTML'    => $open_tag . $close_tag,
		'innerContent' => $inner_content,
	);
}

/**
 * Build a Gutenberg core/separator divider block.
 *
 * @param array<string, mixed> $attrs Optional block attributes.
 * @return array<string, mixed>
 */
function wp_mem_mcp_blocks_build_separator( array $attrs = array() ): array {
	$html = '<hr class="wp-block-separator has-alpha-channel-opacity"' . wp_mem_mcp_blocks_id_attr( $attrs ) . '/>';
	return array(
		'blockName'    => 'core/separator',
		'attrs'        => $attrs,
		'innerBlocks'  => array(),
		'innerHTML'    => $html,
		'innerContent' => array( $html ),
	);
}

/**
 * Build an InnerBlocks-backed wp-mem/callout block using the plugin's tone, icon,
 * core color supports, and optional citation attributes (#5, #10).
 *
 * @param string|array<int, array<string, mixed>> $body_or_blocks Sanitized inline HTML body or nested inner blocks.
 * @param string                                  $tone           Callout tone key.
 * @param string                                  $icon           Optional callout icon key.
 * @param array<string, mixed>                    $attrs          Optional extra block attributes.
 * @param string                                  $citation_html  Optional sanitized inline HTML citation.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_blocks_build_callout( $body_or_blocks, string $tone = 'info', string $icon = '', array $attrs = array(), string $citation_html = '' ) {
	$tones = function_exists( 'wp_mem_feature_5_callout_tones' )
		? wp_mem_feature_5_callout_tones()
		: array(
			'info'    => array( 'icon' => 'info' ),
			'warning' => array( 'icon' => 'alert' ),
			'success' => array( 'icon' => 'check' ),
			'danger'  => array( 'icon' => 'alert' ),
			'neutral' => array( 'icon' => 'note' ),
		);

	if ( ! isset( $tones[ $tone ] ) ) {
		return new WP_Error(
			'wp_mem_invalid_callout_tone',
			__( 'Unsupported callout tone.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$allowed_icons = array( 'info', 'alert', 'check', 'note' );
	if ( '' === $icon ) {
		$icon = (string) $tones[ $tone ]['icon'];
	} elseif ( ! in_array( $icon, $allowed_icons, true ) ) {
		return new WP_Error(
			'wp_mem_invalid_callout_icon',
			__( 'Unsupported callout icon.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$attrs['tone'] = $tone;
	$attrs['icon'] = $icon;
	unset( $attrs['text'] );

	if ( '' !== trim( $citation_html ) ) {
		$attrs['citation'] = wp_mem_mcp_blocks_sanitize_inline_html( $citation_html );
	} else {
		unset( $attrs['citation'] );
	}

	$inner_blocks = array();
	if ( is_array( $body_or_blocks ) ) {
		foreach ( $body_or_blocks as $child ) {
			if ( is_array( $child ) && isset( $child['blockName'] ) ) {
				$inner_blocks[] = $child;
			} elseif ( is_string( $child ) ) {
				$inner_blocks[] = wp_mem_mcp_blocks_build_paragraph( wp_mem_mcp_blocks_sanitize_inline_html( $child ) );
			}
		}
	} else {
		$inner_blocks[] = wp_mem_mcp_blocks_build_paragraph( wp_mem_mcp_blocks_sanitize_inline_html( (string) $body_or_blocks ) );
	}

	if ( empty( $inner_blocks ) ) {
		$inner_blocks[] = wp_mem_mcp_blocks_build_paragraph( '' );
	}

	$inner_content = array( "\n" );
	foreach ( $inner_blocks as $_unused ) {
		$inner_content[] = null;
		$inner_content[] = "\n";
	}

	return array(
		'blockName'    => 'wp-mem/callout',
		'attrs'        => $attrs,
		'innerBlocks'  => $inner_blocks,
		'innerHTML'    => '',
		'innerContent' => $inner_content,
	);
}

/**
 * Build a Gutenberg core/code block preserving exact whitespace, angle brackets, and literal entities.
 *
 * @param string               $code  Literal code text.
 * @param array<string, mixed> $attrs Optional block attributes.
 * @return array<string, mixed>
 */
function wp_mem_mcp_blocks_build_code( string $code, array $attrs = array() ): array {
	$normalized = str_replace( array( "\r\n", "\r" ), "\n", $code );
	$escaped    = htmlspecialchars( $normalized, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	$html       = '<pre class="wp-block-code"' . wp_mem_mcp_blocks_id_attr( $attrs ) . '><code>' . $escaped . '</code></pre>';
	return array(
		'blockName'    => 'core/code',
		'attrs'        => $attrs,
		'innerBlocks'  => array(),
		'innerHTML'    => $html,
		'innerContent' => array( $html ),
	);
}

/**
 * Build a Gutenberg core/table block from validated rectangular sections.
 *
 * @param array<int, array<int, string>> $head    Header rows.
 * @param array<int, array<int, string>> $body    Body rows.
 * @param array<int, array<int, string>> $foot    Footer rows.
 * @param string                         $caption Optional table caption.
 * @param array<string, mixed>           $attrs   Optional block attributes.
 * @return array<string, mixed>
 */
function wp_mem_mcp_blocks_build_table( array $head, array $body, array $foot = array(), string $caption = '', array $attrs = array() ): array {
	$render_section = static function ( string $tag, string $cell_tag, array $rows ): string {
		if ( empty( $rows ) ) {
			return '';
		}
		$tr_html = '';
		foreach ( $rows as $row ) {
			$td_html = '';
			foreach ( $row as $cell ) {
				$td_html .= '<' . $cell_tag . '>' . esc_html( (string) $cell ) . '</' . $cell_tag . '>';
			}
			$tr_html .= '<tr>' . $td_html . '</tr>';
		}
		return '<' . $tag . '>' . $tr_html . '</' . $tag . '>';
	};

	$table_inner = $render_section( 'thead', 'th', $head )
		. $render_section( 'tbody', 'td', $body )
		. $render_section( 'tfoot', 'td', $foot );

	$caption_html = '' !== trim( $caption )
		? '<figcaption class="wp-element-caption">' . esc_html( $caption ) . '</figcaption>'
		: '';

	$html = '<figure class="wp-block-table"' . wp_mem_mcp_blocks_id_attr( $attrs ) . '><table>' . $table_inner . '</table>' . $caption_html . '</figure>';
	return array(
		'blockName'    => 'core/table',
		'attrs'        => $attrs,
		'innerBlocks'  => array(),
		'innerHTML'    => $html,
		'innerContent' => array( $html ),
	);
}

/** A stored link can outlive the editor's grant and reach a wider audience. */
function wp_mem_mcp_blocks_reference( WP_Post $target ): array {
	if ( function_exists( 'wp_mem_feature_24_reference_target' ) ) {
		$ref = wp_mem_feature_24_reference_target( $target, null );
		return array(
			'url'   => $ref['url'],
			'label' => $ref['label'],
		);
	}
	if ( 'publish' === $target->post_status && empty( $target->post_password ) ) {
		return array( 'url' => (string) get_permalink( $target ), 'label' => wp_mem_document_safe_title( $target ) );
	}
	return array(
		'url'   => add_query_arg( 'page_id', (int) $target->ID, home_url( '/' ) ),
		'label' => __( 'Restricted page', 'wp-mem' ),
	);
}

/**
 * Build a standalone core/navigation + core/navigation-link page reference block.
 *
 * @param WP_Post $target Readable target page.
 * @param string  $url    Destination safe to include in a document.
 * @param string  $label  Display label.
 * @return array<string, mixed>
 */
function wp_mem_mcp_blocks_build_page_link( WP_Post $target, string $url, string $label, bool $is_default_label = false ): array {
	$attrs = array(
		'label' => $label,
		'type'  => 'page',
		'id'    => (int) $target->ID,
		'url'   => $url,
		'kind'  => 'post-type',
	);
	if ( $is_default_label ) {
		$attrs['metadata'] = array( 'wpMemDefaultLabel' => true );
	}

	$nav_link = array(
		'blockName'    => 'core/navigation-link',
		'attrs'        => $attrs,
		'innerBlocks'  => array(),
		'innerHTML'    => '',
		'innerContent' => array(),
	);

	return array(
		'blockName'    => 'core/navigation',
		'attrs'        => array( 'overlayMenu' => 'never' ),
		'innerBlocks'  => array( $nav_link ),
		'innerHTML'    => '',
		'innerContent' => array( "\n", null, "\n" ),
	);
}

/**
 * Build a standalone core/buttons + core/button page reference block.
 *
 * @param string       $url              Validated destination URL.
 * @param string       $label            Display label.
 * @param WP_Post|null $target           Optional target page for stable entity metadata.
 * @param bool         $is_default_label Whether the label defaulted to the target title.
 * @return array<string, mixed>
 */
function wp_mem_mcp_blocks_build_button( string $url, string $label, ?WP_Post $target = null, bool $is_default_label = false ): array {
	$btn_html = '<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a></div>';
	$attrs    = array();
	if ( $target instanceof WP_Post ) {
		$meta = array( 'wpMemTargetPageId' => (int) $target->ID );
		if ( $is_default_label ) {
			$meta['wpMemDefaultLabel'] = true;
		}
		$attrs['metadata'] = $meta;
	}
	$button = array(
		'blockName'    => 'core/button',
		'attrs'        => $attrs,
		'innerBlocks'  => array(),
		'innerHTML'    => $btn_html,
		'innerContent' => array( $btn_html ),
	);

	return array(
		'blockName'    => 'core/buttons',
		'attrs'        => array(),
		'innerBlocks'  => array( $button ),
		'innerHTML'    => '<div class="wp-block-buttons"></div>',
		'innerContent' => array( '<div class="wp-block-buttons">', null, '</div>' ),
	);
}

/**
 * Build a single insertable workspace block from structured type or slash command input.
 *
 * @param array<string, mixed> $input Ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_blocks_build_from_input( array $input ) {
	$has_type = isset( $input['type'] ) && '' !== trim( (string) $input['type'] );
	$has_cmd  = isset( $input['command'] ) && '' !== trim( (string) $input['command'] );

	if ( ! $has_type && ! $has_cmd ) {
		return new WP_Error(
			'wp_mem_missing_block_type',
			__( 'Provide either type or a slash command to insert a block.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$defaults = array();
	$type     = '';
	if ( $has_cmd ) {
		$resolved = wp_mem_mcp_blocks_resolve_command( (string) $input['command'] );
		if ( null === $resolved ) {
			return new WP_Error(
				'wp_mem_unknown_command',
				__( 'Unknown or unsupported slash command.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		$type     = $resolved['type'];
		$defaults = $resolved['defaults'];
		if ( $has_type && (string) $input['type'] !== $type ) {
			return new WP_Error(
				'wp_mem_conflicting_block_type',
				__( 'The supplied type conflicts with the resolved slash command.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
	} else {
		$type = (string) $input['type'];
	}

	$attrs = array();
	if ( isset( $input['anchor'] ) && '' !== trim( (string) $input['anchor'] ) ) {
		$anchor = sanitize_html_class( trim( (string) $input['anchor'] ) );
		if ( '' === $anchor ) {
			return new WP_Error(
				'wp_mem_invalid_anchor',
				__( 'Anchor must contain valid HTML identifier characters.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		$attrs['anchor'] = $anchor;
	}

	$text = isset( $input['text'] ) ? (string) $input['text'] : '';

	switch ( $type ) {
		case 'paragraph':
			return wp_mem_mcp_blocks_build_paragraph( esc_html( $text ), $attrs );

		case 'heading':
			$level = isset( $input['level'] ) ? (int) $input['level'] : (int) ( $defaults['level'] ?? 2 );
			if ( $level < 1 || $level > 6 ) {
				return new WP_Error( 'wp_mem_invalid_heading_level', __( 'Heading level must be between 1 and 6.', 'wp-mem' ), array( 'status' => 400 ) );
			}
			return wp_mem_mcp_blocks_build_heading( esc_html( $text ), $level, $attrs );

		case 'list':
			$ordered = isset( $input['ordered'] ) ? (bool) $input['ordered'] : (bool) ( $defaults['ordered'] ?? false );
			$raw_items = isset( $input['items'] ) && is_array( $input['items'] ) ? $input['items'] : ( '' !== $text ? array( $text ) : array() );
			$escaped   = array_map( static fn( $item ): string => esc_html( (string) $item ), $raw_items );
			return wp_mem_mcp_blocks_build_list( $escaped, $ordered, $attrs );

		case 'checklist':
			$items = array();
			if ( isset( $input['checklistItems'] ) && is_array( $input['checklistItems'] ) ) {
				foreach ( $input['checklistItems'] as $item ) {
					if ( is_array( $item ) ) {
						$entry = array(
							'id'      => isset( $item['id'] ) ? (string) $item['id'] : '',
							'text'    => esc_html( (string) ( $item['text'] ?? '' ) ),
							'checked' => ! empty( $item['checked'] ),
						);
						if ( isset( $item['depth'] ) ) {
							$entry['depth'] = max( 0, min( 5, (int) $item['depth'] ) );
						}
						if ( ! empty( $item['listOrdered'] ) ) {
							$entry['listOrdered'] = true;
						}
						$items[] = $entry;
					}
				}
			} elseif ( isset( $input['items'] ) && is_array( $input['items'] ) ) {
				foreach ( $input['items'] as $label ) {
					$items[] = array(
						'text'    => esc_html( (string) $label ),
						'checked' => false,
					);
				}
			} elseif ( '' !== $text ) {
				$items[] = array(
					'text'    => esc_html( $text ),
					'checked' => false,
				);
			}
			if ( ! empty( $input['ordered'] ) ) {
				$attrs['ordered'] = true;
			}
			return wp_mem_mcp_blocks_build_checklist( $items, $attrs );

		case 'details':
			$summary = isset( $input['summary'] ) ? (string) $input['summary'] : $text;
			$body    = array();
			if ( isset( $input['body'] ) && is_array( $input['body'] ) ) {
				$body = array_map( 'strval', $input['body'] );
			} elseif ( isset( $input['body'] ) && is_string( $input['body'] ) && '' !== $input['body'] ) {
				$body = array( $input['body'] );
			}
			$open = ! empty( $input['open'] );
			return wp_mem_mcp_blocks_build_details( $summary, $body, $open, $attrs );

		case 'quote':
			$paras = array();
			if ( isset( $input['body'] ) && is_array( $input['body'] ) && ! empty( $input['body'] ) ) {
				foreach ( $input['body'] as $p ) {
					$paras[] = esc_html( (string) $p );
				}
			} elseif ( isset( $input['body'] ) && is_string( $input['body'] ) && '' !== $input['body'] ) {
				$paras[] = esc_html( $input['body'] );
			} else {
				$paras[] = esc_html( $text );
			}
			$citation = isset( $input['citation'] ) ? (string) $input['citation'] : '';
			return wp_mem_mcp_blocks_build_quote( $paras, $citation, $attrs );

		case 'separator':
			return wp_mem_mcp_blocks_build_separator( $attrs );

		case 'callout':
			$tone = isset( $input['tone'] ) && '' !== (string) $input['tone'] ? (string) $input['tone'] : (string) ( $defaults['tone'] ?? 'info' );
			$icon = isset( $input['icon'] ) ? (string) $input['icon'] : '';
			if ( isset( $input['backgroundColor'] ) && '' !== trim( (string) $input['backgroundColor'] ) ) {
				$bg_color = wp_mem_mcp_blocks_resolve_color_input( (string) $input['backgroundColor'] );
				if ( is_wp_error( $bg_color ) ) {
					return $bg_color;
				}
				if ( ! empty( $bg_color['slug'] ) ) {
					$attrs['backgroundColor'] = $bg_color['slug'];
				} else {
					$attrs['style']['color']['background'] = $bg_color['color'];
				}
			}
			if ( isset( $input['textColor'] ) && '' !== trim( (string) $input['textColor'] ) ) {
				$fg_color = wp_mem_mcp_blocks_resolve_color_input( (string) $input['textColor'] );
				if ( is_wp_error( $fg_color ) ) {
					return $fg_color;
				}
				if ( ! empty( $fg_color['slug'] ) ) {
					$attrs['textColor'] = $fg_color['slug'];
				} else {
					$attrs['style']['color']['text'] = $fg_color['color'];
				}
			}
			$callout_body = array();
			if ( isset( $input['body'] ) && is_array( $input['body'] ) && ! empty( $input['body'] ) ) {
				foreach ( $input['body'] as $para ) {
					$callout_body[] = esc_html( (string) $para );
				}
			} elseif ( isset( $input['body'] ) && is_string( $input['body'] ) && '' !== $input['body'] ) {
				$callout_body[] = esc_html( $input['body'] );
			} else {
				$callout_body[] = esc_html( $text );
			}
			$callout_citation = isset( $input['citation'] ) && '' !== trim( (string) $input['citation'] )
				? esc_html( (string) $input['citation'] )
				: '';
			return wp_mem_mcp_blocks_build_callout( $callout_body, $tone, $icon, $attrs, $callout_citation );

		case 'code':
			$code_text = array_key_exists( 'code', $input ) ? (string) $input['code'] : $text;
			return wp_mem_mcp_blocks_build_code( $code_text, $attrs );

		default:
			return new WP_Error(
				'wp_mem_unsupported_block_type',
				__( 'Unsupported workspace block type.', 'wp-mem' ),
				array( 'status' => 400 )
			);
	}
}

/**
 * Convert a non-task Markdown chunk into modernized Gutenberg block arrays.
 *
 * @param string $chunk Markdown text chunk without unescaped task-list blocks.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_mcp_blocks_convert_markdown_chunk( string $chunk ): array {
	if ( '' === trim( $chunk ) ) {
		return array();
	}

	if ( function_exists( 'wp_mem_transfer_markdown_to_blocks' ) ) {
		$converted = wp_mem_transfer_markdown_to_blocks( $chunk );
		$raw       = isset( $converted['blocks'] ) ? (string) $converted['blocks'] : '';
		$parsed    = wp_mem_mcp_blocks_parse_top_level( $raw );
	} else {
		$parsed = array( wp_mem_mcp_blocks_build_paragraph( esc_html( trim( $chunk ) ) ) );
	}

	// Upgrade legacy list/quote markup from the importer to modern Gutenberg nested blocks.
	$modernized = array();
	foreach ( $parsed as $block ) {
		$name  = (string) ( $block['blockName'] ?? '' );
		$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();

		if ( 'core/list' === $name && empty( $block['innerBlocks'] ) ) {
			$ordered      = ! empty( $attrs['ordered'] ) || false !== stripos( (string) ( $block['innerHTML'] ?? '' ), '<ol' );
			$items_html   = wp_mem_mcp_blocks_extract_list_items_html( $block );
			$modernized[] = wp_mem_mcp_blocks_build_list( $items_html, $ordered, $attrs );
			continue;
		}

		if ( 'core/quote' === $name && empty( $block['innerBlocks'] ) ) {
			$inner_html = (string) ( $block['innerHTML'] ?? '' );
			$paras      = array();
			if ( preg_match_all( '/<p\b[^>]*>(.*?)<\/p>/is', $inner_html, $m ) ) {
				foreach ( $m[1] as $p_html ) {
					$paras[] = wp_mem_mcp_blocks_sanitize_inline_html( $p_html );
				}
			}
			if ( empty( $paras ) ) {
				$paras[] = wp_mem_mcp_blocks_sanitize_inline_html( wp_strip_all_tags( $inner_html ) );
			}
			$modernized[] = wp_mem_mcp_blocks_build_quote( $paras, '', $attrs );
			continue;
		}

		$modernized[] = $block;
	}

	return $modernized;
}

/**
 * Match a Markdown task-list item line (outside fenced code blocks) for #8.
 *
 * Recognizes GFM task items (`- [ ] Open`, `- [x] Done`, `* [X] Done`, `- [ ]`) and
 * standalone task shortcuts (`[] Task`, `[ ] Task`, `[x] Task`, `[X] Task`, `[] `).
 * Leaves inline markers, no-space markers (`[]NoSpace`, `- [ ]NoSpace`), and escaped
 * markers (`\[] Task`, `- \[ ] Open`) untouched.
 *
 * @param string $line Single raw line.
 * @return array{checked:bool,label:string}|null
 */
function wp_mem_mcp_blocks_match_task_line( string $line ): ?array {
	if ( preg_match( '/^[ \t]*[-*+][ \t]+\[([ xX]?)\](?:[ \t]+(.*)|[ \t]*)$/', $line, $m ) ) {
		return array(
			'checked' => 'x' === strtolower( $m[1] ),
			'label'   => isset( $m[2] ) ? trim( $m[2] ) : '',
		);
	}
	if ( preg_match( '/^[ \t]*\[([ xX]?)\][ \t]+(.*)$/', $line, $m ) ) {
		return array(
			'checked' => 'x' === strtolower( $m[1] ),
			'label'   => trim( $m[2] ),
		);
	}
	return null;
}

/**
 * Convert Markdown shortcut input into modern Gutenberg block arrays, mapping
 * task-list syntax to wp-mem/checklist (#8) and reusing wp_mem_transfer_markdown_to_blocks
 * for headings, ordinary lists, quotes, dividers, code fences, and paragraphs.
 *
 * @param string $markdown Markdown text.
 * @return array<int, array<string, mixed>>|WP_Error
 */
function wp_mem_mcp_blocks_markdown_to_blocks( string $markdown ) {
	if ( '' === trim( $markdown ) ) {
		return new WP_Error(
			'wp_mem_empty_markdown',
			__( 'Markdown input cannot be empty.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$normalized   = str_replace( array( "\r\n", "\r" ), "\n", $markdown );
	$lines        = explode( "\n", $normalized );
	$total        = count( $lines );
	$blocks       = array();
	$buffer       = array();
	$in_fence     = false;
	$i            = 0;

	$flush_buffer = static function () use ( &$buffer, &$blocks ): void {
		if ( empty( $buffer ) ) {
			return;
		}
		$chunk_blocks = wp_mem_mcp_blocks_convert_markdown_chunk( implode( "\n", $buffer ) );
		foreach ( $chunk_blocks as $cb ) {
			$blocks[] = $cb;
		}
		$buffer = array();
	};

	while ( $i < $total ) {
		$line    = $lines[ $i ];
		$trimmed = trim( $line );

		if ( preg_match( '/^```/', $trimmed ) ) {
			$in_fence = ! $in_fence;
			$buffer[] = $line;
			++$i;
			continue;
		}

		if ( $in_fence ) {
			$buffer[] = $line;
			++$i;
			continue;
		}

		// Handle backslash-escaped leading dash `\- [ ] ...` directly as a literal paragraph.
		if ( preg_match( '/^[ \t]*\\\\([-*+][ \t]+\[[ xX]?\].*)$/', $line, $esc_dash ) ) {
			$flush_buffer();
			$literal  = function_exists( 'wp_mem_transfer_markdown_inline' )
				? wp_mem_transfer_markdown_inline( $esc_dash[1] )
				: esc_html( $esc_dash[1] );
			$blocks[] = wp_mem_mcp_blocks_build_paragraph( wp_mem_mcp_blocks_sanitize_inline_html( $literal ) );
			++$i;
			continue;
		}

		$task = wp_mem_mcp_blocks_match_task_line( $line );
		if ( null !== $task ) {
			$flush_buffer();
			$task_items = array();
			while ( $i < $total ) {
				$cur_task = wp_mem_mcp_blocks_match_task_line( $lines[ $i ] );
				if ( null === $cur_task ) {
					break;
				}
				$label_html   = '' !== $cur_task['label']
					? ( function_exists( 'wp_mem_transfer_markdown_inline' )
						? wp_mem_transfer_markdown_inline( $cur_task['label'] )
						: esc_html( $cur_task['label'] ) )
					: '';
				$task_items[] = array(
					'id'      => 't' . ( count( $task_items ) + 1 ),
					'text'    => wp_mem_mcp_blocks_sanitize_inline_html( $label_html ),
					'checked' => $cur_task['checked'],
				);
				++$i;
			}
			$blocks[] = wp_mem_mcp_blocks_build_checklist( $task_items );
			continue;
		}

		// Let the importer identify the list type before removing escapes from literal task markers.
		$buffer[] = $line;
		++$i;
	}

	$flush_buffer();

	if ( empty( $blocks ) ) {
		return new WP_Error(
			'wp_mem_empty_markdown',
			__( 'Markdown input did not produce any blocks.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	return $blocks;
}

/**
 * Collect all DOMText nodes and their UTF-8 character spans under a root element.
 *
 * @param DOMNode $node   Current node.
 * @param int     $offset Running UTF-8 character offset (by ref).
 * @param array   $spans  Collected span entries (by ref).
 * @return void
 */
function wp_mem_mcp_blocks_collect_text_spans( DOMNode $node, int &$offset, array &$spans ): void {
	foreach ( $node->childNodes as $child ) {
		if ( $child instanceof DOMText ) {
			$len     = mb_strlen( $child->data, 'UTF-8' );
			$spans[] = array(
				'node'  => $child,
				'start' => $offset,
				'end'   => $offset + $len,
				'text'  => $child->data,
			);
			$offset += $len;
		} elseif ( $child instanceof DOMElement ) {
			if ( 'br' !== strtolower( $child->tagName ) ) {
				wp_mem_mcp_blocks_collect_text_spans( $child, $offset, $spans );
			}
		}
	}
}

/**
 * Find the nearest ancestor element with one of the given lowercase tag names (stopping at $root).
 *
 * @param DOMNode    $node  Starting node.
 * @param DOMElement $root  Boundary root element.
 * @param string[]   $tags  Allowed lowercase tag names.
 * @return DOMElement|null
 */
function wp_mem_mcp_blocks_find_ancestor_tag( DOMNode $node, DOMElement $root, array $tags ): ?DOMElement {
	$cur = $node->parentNode;
	while ( $cur instanceof DOMElement && $cur !== $root ) {
		if ( in_array( strtolower( $cur->tagName ), $tags, true ) ) {
			return $cur;
		}
		$cur = $cur->parentNode;
	}
	return null;
}

/**
 * Unwrap an inline DOMElement by hoisting all its children into its parent.
 *
 * @param DOMElement $element Element to unwrap.
 * @return void
 */
function wp_mem_mcp_blocks_unwrap_element( DOMElement $element ): void {
	$parent = $element->parentNode;
	if ( ! $parent ) {
		return;
	}
	while ( $element->firstChild ) {
		$parent->insertBefore( $element->firstChild, $element );
	}
	$parent->removeChild( $element );
}

/**
 * Remove a formatting tag from a specific text node, splitting an ancestor wrapper if needed
 * so sibling text outside the selection retains its formatting.
 *
 * @param DOMDocument $dom       DOM document.
 * @param DOMElement  $root      Root wrapper.
 * @param DOMText     $text_node Exact text node inside the selection.
 * @param string[]    $tags      Matching lowercase tag names to remove.
 * @return bool Whether a matching ancestor tag was removed.
 */
function wp_mem_mcp_blocks_remove_tag_from_text_node( DOMDocument $dom, DOMElement $root, DOMText $text_node, array $tags ): bool {
	$ancestor = wp_mem_mcp_blocks_find_ancestor_tag( $text_node, $root, $tags );
	if ( ! $ancestor || ! $ancestor->parentNode ) {
		return false;
	}

	// Build the chain of intermediate wrappers from ancestor down to text_node.
	$path = array();
	$cur  = $text_node;
	while ( $cur && $cur !== $ancestor ) {
		$path[] = $cur;
		$cur    = $cur->parentNode;
	}
	$direct_child = end( $path );

	$has_before = false;
	$has_after  = false;
	$seen_self  = false;
	foreach ( $ancestor->childNodes as $sibling ) {
		if ( $sibling === $direct_child ) {
			$seen_self = true;
			continue;
		}
		if ( ! $seen_self ) {
			$has_before = true;
		} else {
			$has_after = true;
		}
	}

	// If text_node is nested inside another tag inside $ancestor, split only if $ancestor has no siblings outside.
	if ( count( $path ) === 1 && ( $has_before || $has_after ) ) {
		$parent = $ancestor->parentNode;
		if ( $has_before ) {
			$before_clone = $ancestor->cloneNode( false );
			while ( $ancestor->firstChild && $ancestor->firstChild !== $text_node ) {
				$before_clone->appendChild( $ancestor->firstChild );
			}
			$parent->insertBefore( $before_clone, $ancestor );
		}

		$parent->insertBefore( $text_node, $ancestor );

		if ( ! $has_after ) {
			$parent->removeChild( $ancestor );
		}
		return true;
	}

	wp_mem_mcp_blocks_unwrap_element( $ancestor );
	return true;
}

/**
 * Apply an inline formatting add/update/remove operation to an HTML fragment.
 *
 * Preserves adjacent markup and rejects stale selections or invalid ranges with 409/400.
 *
 * @param string               $html         Current inner HTML fragment.
 * @param array<string, mixed> $input        Formatting input.
 * @param string|null          $resolved_url Validated destination URL for link add/update.
 * @return string|WP_Error
 */
function wp_mem_mcp_blocks_edit_inline_html( string $html, array $input, ?string $resolved_url = null ) {
	$action = (string) ( $input['action'] ?? 'add' );
	$format = (string) ( $input['format'] ?? '' );

	$tag_map = array(
		'bold'      => array( 'strong', 'b' ),
		'italic'    => array( 'em', 'i' ),
		'highlight' => array( 'mark' ),
		'code'      => array( 'code' ),
		'link'      => array( 'a' ),
	);
	if ( ! isset( $tag_map[ $format ] ) ) {
		return new WP_Error( 'wp_mem_invalid_format', __( 'Unsupported inline format.', 'wp-mem' ), array( 'status' => 400 ) );
	}

	$loaded = wp_mem_mcp_blocks_load_dom( $html );
	if ( ! $loaded ) {
		return new WP_Error( 'wp_mem_dom_error', __( 'Could not parse block markup.', 'wp-mem' ), array( 'status' => 500 ) );
	}
	$dom  = $loaded['dom'];
	$root = $loaded['root'];

	$offset = 0;
	$spans  = array();
	wp_mem_mcp_blocks_collect_text_spans( $root, $offset, $spans );
	$plain = '';
	foreach ( $spans as $span ) {
		$plain .= $span['text'];
	}
	$plain_len = mb_strlen( $plain, 'UTF-8' );

	$has_text  = isset( $input['text'] ) && '' !== (string) $input['text'];
	$has_start = array_key_exists( 'start', $input ) && null !== $input['start'];
	$has_end   = array_key_exists( 'end', $input ) && null !== $input['end'];

	if ( ! $has_text && ( ! $has_start || ! $has_end ) ) {
		return new WP_Error(
			'wp_mem_missing_selection',
			__( 'Specify target text or both start and end character offsets.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	if ( $has_start !== $has_end ) {
		return new WP_Error(
			'wp_mem_invalid_selection',
			__( 'Both start and end offsets must be provided together.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$sel_start = 0;
	$sel_end   = 0;

	if ( $has_start && $has_end ) {
		$sel_start = (int) $input['start'];
		$sel_end   = (int) $input['end'];
		if ( $sel_start < 0 || $sel_end <= $sel_start || $sel_end > $plain_len ) {
			return new WP_Error(
				'wp_mem_stale_selection',
				__( 'The specified character range is out of bounds for this block.', 'wp-mem' ),
				array( 'status' => 409 )
			);
		}
		if ( $has_text ) {
			$actual = mb_substr( $plain, $sel_start, $sel_end - $sel_start, 'UTF-8' );
			if ( $actual !== (string) $input['text'] ) {
				return new WP_Error(
					'wp_mem_stale_selection',
					__( 'The selected range text no longer matches the document.', 'wp-mem' ),
					array( 'status' => 409 )
				);
			}
		}
	} else {
		$needle     = (string) $input['text'];
		$needle_len = mb_strlen( $needle, 'UTF-8' );
		$occurrence = isset( $input['occurrence'] ) ? max( 1, (int) $input['occurrence'] ) : 1;
		$search_pos = 0;
		$found      = -1;
		for ( $occ = 0; $occ < $occurrence; $occ++ ) {
			$pos = mb_strpos( $plain, $needle, $search_pos, 'UTF-8' );
			if ( false === $pos ) {
				$found = -1;
				break;
			}
			$found      = $pos;
			$search_pos = $pos + $needle_len;
		}
		if ( $found < 0 ) {
			return new WP_Error(
				'wp_mem_stale_selection',
				__( 'The selected text could not be found in this block.', 'wp-mem' ),
				array( 'status' => 409 )
			);
		}
		$sel_start = $found;
		$sel_end   = $found + $needle_len;
	}

	// Split boundary text nodes so [sel_start, sel_end) aligns with whole DOMText nodes.
	foreach ( $spans as $span ) {
		/** @var DOMText $node */
		$node = $span['node'];
		$s    = $span['start'];
		$e    = $span['end'];

		if ( $e <= $sel_start || $s >= $sel_end ) {
			continue;
		}

		// Split end first (at higher offset) so the start split offset stays valid.
		if ( $sel_end < $e ) {
			$local_end = $sel_end - $s;
			$before    = mb_substr( $node->data, 0, $local_end, 'UTF-8' );
			$after     = mb_substr( $node->data, $local_end, null, 'UTF-8' );
			$node->data = $before;
			$after_node = $dom->createTextNode( $after );
			if ( $node->nextSibling ) {
				$node->parentNode->insertBefore( $after_node, $node->nextSibling );
			} else {
				$node->parentNode->appendChild( $after_node );
			}
			$e = $sel_end;
		}

		if ( $sel_start > $s ) {
			$local_start = $sel_start - $s;
			$before      = mb_substr( $node->data, 0, $local_start, 'UTF-8' );
			$selected    = mb_substr( $node->data, $local_start, null, 'UTF-8' );
			$node->data  = $before;
			$sel_node    = $dom->createTextNode( $selected );
			if ( $node->nextSibling ) {
				$node->parentNode->insertBefore( $sel_node, $node->nextSibling );
			} else {
				$node->parentNode->appendChild( $sel_node );
			}
		}
	}

	// Re-collect exact text nodes falling inside [sel_start, sel_end).
	$offset = 0;
	$spans  = array();
	wp_mem_mcp_blocks_collect_text_spans( $root, $offset, $spans );
	$selected_nodes = array();
	foreach ( $spans as $span ) {
		if ( $span['start'] >= $sel_start && $span['end'] <= $sel_end && '' !== $span['text'] ) {
			$selected_nodes[] = $span['node'];
		}
	}

	if ( empty( $selected_nodes ) ) {
		return new WP_Error(
			'wp_mem_stale_selection',
			__( 'The selection did not resolve to any editable text.', 'wp-mem' ),
			array( 'status' => 409 )
		);
	}

	$matching_tags = $tag_map[ $format ];

	if ( 'update' === $action ) {
		if ( ! in_array( $format, array( 'link', 'highlight' ), true ) ) {
			return new WP_Error(
				'wp_mem_invalid_action',
				__( 'Only link and highlight formats support update; use add or remove for other styles.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		$targets = array();
		foreach ( $selected_nodes as $t_node ) {
			$anc = wp_mem_mcp_blocks_find_ancestor_tag( $t_node, $root, $matching_tags );
			if ( $anc && ! in_array( $anc, $targets, true ) ) {
				$targets[] = $anc;
			}
		}
		if ( empty( $targets ) ) {
			return new WP_Error(
				'wp_mem_stale_selection',
				__( 'No matching inline format exists on the selected text to update.', 'wp-mem' ),
				array( 'status' => 409 )
			);
		}
		foreach ( $targets as $el ) {
			if ( 'link' === $format ) {
				$el->setAttribute( 'href', (string) $resolved_url );
				if ( array_key_exists( 'newTab', $input ) ) {
					if ( ! empty( $input['newTab'] ) ) {
						$el->setAttribute( 'target', '_blank' );
						$el->setAttribute( 'rel', 'noopener noreferrer' );
					} else {
						$el->removeAttribute( 'target' );
						$el->removeAttribute( 'rel' );
					}
				}
			} elseif ( 'highlight' === $format ) {
				$hl_attrs = wp_mem_mcp_blocks_resolve_highlight_attrs( $input );
				if ( is_wp_error( $hl_attrs ) ) {
					return $hl_attrs;
				}
				$el->setAttribute( 'class', $hl_attrs['class'] );
				$el->setAttribute( 'style', $hl_attrs['style'] );
				if ( null !== $hl_attrs['dataColor'] ) {
					$el->setAttribute( 'data-color', $hl_attrs['dataColor'] );
				} else {
					$el->removeAttribute( 'data-color' );
				}
			}
		}

		return wp_mem_mcp_blocks_save_dom_children( $dom, $root );
	}

	if ( 'remove' === $action ) {
		$removed = false;
		foreach ( $selected_nodes as $t_node ) {
			if ( wp_mem_mcp_blocks_remove_tag_from_text_node( $dom, $root, $t_node, $matching_tags ) ) {
				$removed = true;
			}
		}
		if ( ! $removed ) {
			return new WP_Error(
				'wp_mem_stale_selection',
				__( 'The selected text does not have that inline format applied.', 'wp-mem' ),
				array( 'status' => 409 )
			);
		}
		return wp_mem_mcp_blocks_save_dom_children( $dom, $root );
	}

	// Action === 'add'.
	$primary_tag = $matching_tags[0];
	$hl_attrs    = null;
	if ( 'highlight' === $format ) {
		$resolved_hl = wp_mem_mcp_blocks_resolve_highlight_attrs( $input );
		if ( is_wp_error( $resolved_hl ) ) {
			return $resolved_hl;
		}
		$hl_attrs = $resolved_hl;
	}

	if ( 'link' === $format ) {
		foreach ( $selected_nodes as $t_node ) {
			if ( wp_mem_mcp_blocks_find_ancestor_tag( $t_node, $root, array( 'a' ) ) ) {
				return new WP_Error(
					'wp_mem_nested_link',
					__( 'The selected text already contains a link. Use action "update" to retarget it.', 'wp-mem' ),
					array( 'status' => 409 )
				);
			}
		}
	}

	$make_wrapper = static function () use ( $dom, $primary_tag, $format, $resolved_url, $input, $hl_attrs ): DOMElement {
		$el = $dom->createElement( $primary_tag );
		if ( 'link' === $format ) {
			$el->setAttribute( 'href', (string) $resolved_url );
			if ( ! empty( $input['newTab'] ) ) {
				$el->setAttribute( 'target', '_blank' );
				$el->setAttribute( 'rel', 'noopener noreferrer' );
			}
		} elseif ( 'highlight' === $format && is_array( $hl_attrs ) ) {
			$el->setAttribute( 'class', $hl_attrs['class'] );
			$el->setAttribute( 'style', $hl_attrs['style'] );
			if ( null !== $hl_attrs['dataColor'] ) {
				$el->setAttribute( 'data-color', $hl_attrs['dataColor'] );
			}
		}
		return $el;
	};

	// Lift nodes that completely cover their parent inline wrapper so a single <a>/<strong> can wrap cleanly.
	$wrap_targets = array();
	foreach ( $selected_nodes as $t_node ) {
		if ( wp_mem_mcp_blocks_find_ancestor_tag( $t_node, $root, $matching_tags ) ) {
			continue;
		}
		$candidate = $t_node;
		while (
			$candidate->parentNode instanceof DOMElement &&
			$candidate->parentNode !== $root &&
			1 === $candidate->parentNode->childNodes->length &&
			'link' === $format
		) {
			$candidate = $candidate->parentNode;
		}
		if ( ! in_array( $candidate, $wrap_targets, true ) ) {
			$wrap_targets[] = $candidate;
		}
	}

	// Group consecutive sibling targets sharing the same parent into a single wrapper element.
	$idx = 0;
	$len = count( $wrap_targets );
	while ( $idx < $len ) {
		$first = $wrap_targets[ $idx ];
		$group = array( $first );
		while (
			$idx + 1 < $len &&
			$wrap_targets[ $idx + 1 ]->parentNode === $first->parentNode &&
			$wrap_targets[ $idx ]->nextSibling === $wrap_targets[ $idx + 1 ]
		) {
			++$idx;
			$group[] = $wrap_targets[ $idx ];
		}

		$wrapper = $make_wrapper();
		$first->parentNode->insertBefore( $wrapper, $first );
		foreach ( $group as $member ) {
			$wrapper->appendChild( $member );
		}
		++$idx;
	}

	return wp_mem_mcp_blocks_save_dom_children( $dom, $root );
}

/**
 * Apply an inline formatting change to a parsed block (paragraph, heading, callout, quote, list, or checklist).
 *
 * @param array<string, mixed> $block        Parsed block (modified by reference).
 * @param array<string, mixed> $input        Ability input.
 * @param string|null          $resolved_url Validated destination URL for links.
 * @return true|WP_Error
 */
function wp_mem_mcp_blocks_apply_inline_to_block( array &$block, array $input, ?string $resolved_url = null ) {
	$name = (string) ( $block['blockName'] ?? '' );

	$edit_wrapped_tag = static function ( array &$target_block, string $tag_pattern ) use ( $input, $resolved_url ) {
		$raw = (string) ( $target_block['innerHTML'] ?? '' );
		if ( ! preg_match( $tag_pattern, $raw, $m ) ) {
			return new WP_Error(
				'wp_mem_block_not_formattable',
				__( 'Block markup cannot be inline-formatted safely.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		$edited = wp_mem_mcp_blocks_edit_inline_html( $m[3], $input, $resolved_url );
		if ( is_wp_error( $edited ) ) {
			return $edited;
		}
		$rebuilt                       = $m[1] . $edited . $m[4];
		$target_block['innerHTML']     = $rebuilt;
		$target_block['innerContent']  = array( $rebuilt );
		return true;
	};

	if ( 'core/paragraph' === $name ) {
		return $edit_wrapped_tag( $block, '~^(\s*<(p)(?:\s[^>]*)?>)(.*)(</\2>\s*)$~isD' );
	}

	if ( 'core/heading' === $name ) {
		return $edit_wrapped_tag( $block, '~^(\s*<(h[1-6])(?:\s[^>]*)?>)(.*)(</\2>\s*)$~isD' );
	}

	if ( 'wp-mem/callout' === $name ) {
		if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			$item_index = isset( $input['itemIndex'] ) ? (int) $input['itemIndex'] : 0;
			if ( isset( $block['innerBlocks'][ $item_index ] ) ) {
				return wp_mem_mcp_blocks_apply_inline_to_block( $block['innerBlocks'][ $item_index ], $input, $resolved_url );
			}
			return new WP_Error( 'wp_mem_block_not_found', __( 'Target nested block inside callout was not found.', 'wp-mem' ), array( 'status' => 404 ) );
		}
		$raw = trim( (string) ( $block['innerHTML'] ?? '' ) );
		if ( '' !== $raw && preg_match( '~^(\s*<(p)(?:\s[^>]*)?>)(.*)(</\2>\s*)$~isD', $raw ) ) {
			return $edit_wrapped_tag( $block, '~^(\s*<(p)(?:\s[^>]*)?>)(.*)(</\2>\s*)$~isD' );
		}
		$fallback = isset( $block['attrs']['text'] ) ? (string) $block['attrs']['text'] : '';
		$edited   = wp_mem_mcp_blocks_edit_inline_html( $fallback, $input, $resolved_url );
		if ( is_wp_error( $edited ) ) {
			return $edited;
		}
		unset( $block['attrs']['text'] );
		$para                  = wp_mem_mcp_blocks_build_paragraph( $edited );
		$block['innerBlocks']  = array( $para );
		$block['innerHTML']    = '';
		$block['innerContent'] = array( "\n", null, "\n" );
		return true;
	}

	if ( 'core/quote' === $name ) {
		$item_index = isset( $input['itemIndex'] ) ? (int) $input['itemIndex'] : 0;
		if ( ! empty( $block['innerBlocks'] ) && isset( $block['innerBlocks'][ $item_index ] ) ) {
			return wp_mem_mcp_blocks_apply_inline_to_block( $block['innerBlocks'][ $item_index ], $input, $resolved_url );
		}
		return new WP_Error( 'wp_mem_block_not_found', __( 'Target paragraph inside quote block was not found.', 'wp-mem' ), array( 'status' => 404 ) );
	}

	if ( 'core/list' === $name ) {
		$item_index = isset( $input['itemIndex'] ) ? (int) $input['itemIndex'] : 0;
		if ( ! empty( $block['innerBlocks'] ) && isset( $block['innerBlocks'][ $item_index ] ) && 'core/list-item' === ( $block['innerBlocks'][ $item_index ]['blockName'] ?? '' ) ) {
			return $edit_wrapped_tag( $block['innerBlocks'][ $item_index ], '~^(\s*<(li)(?:\s[^>]*)?>)(.*)(</\2>\s*)$~isD' );
		}
		return new WP_Error( 'wp_mem_block_not_found', __( 'Target item inside list block was not found.', 'wp-mem' ), array( 'status' => 404 ) );
	}

	if ( 'wp-mem/checklist' === $name ) {
		$items = isset( $block['attrs']['items'] ) && is_array( $block['attrs']['items'] ) ? $block['attrs']['items'] : array();
		$target_idx = -1;
		if ( isset( $input['itemId'] ) && '' !== (string) $input['itemId'] ) {
			$want = (string) $input['itemId'];
			foreach ( $items as $i => $item ) {
				$cid = isset( $item['id'] ) && '' !== (string) $item['id'] ? (string) $item['id'] : 'item-' . ( $i + 1 );
				if ( $cid === $want ) {
					$target_idx = $i;
					break;
				}
			}
		} else {
			$cand = isset( $input['itemIndex'] ) ? (int) $input['itemIndex'] : 0;
			if ( isset( $items[ $cand ] ) ) {
				$target_idx = $cand;
			}
		}
		if ( $target_idx < 0 || ! is_array( $items[ $target_idx ] ) ) {
			return new WP_Error( 'wp_mem_checklist_item_not_found', __( 'Checklist item not found.', 'wp-mem' ), array( 'status' => 404 ) );
		}
		$edited = wp_mem_mcp_blocks_edit_inline_html( (string) ( $items[ $target_idx ]['text'] ?? '' ), $input, $resolved_url );
		if ( is_wp_error( $edited ) ) {
			return $edited;
		}
		$items[ $target_idx ]['text'] = wp_mem_mcp_blocks_sanitize_inline_html( $edited );
		$block['attrs']['items']      = $items;
		return true;
	}

	return new WP_Error(
		'wp_mem_block_not_formattable',
		__( 'Inline formatting is not supported on this block type.', 'wp-mem' ),
		array( 'status' => 400 )
	);
}

/**
 * Extract the sanitized inline HTML citation from a core/quote or wp-mem/callout block (#10).
 *
 * @param array<string, mixed> $block Parsed block.
 * @return string
 */
function wp_mem_mcp_blocks_extract_citation_html( array $block ): string {
	$name = (string) ( $block['blockName'] ?? '' );
	if ( 'core/quote' === $name ) {
		$raw = (string) ( $block['innerHTML'] ?? '' );
		if ( preg_match( '/<cite\b[^>]*>(.*?)<\/cite>/is', $raw, $m ) ) {
			return trim( wp_mem_mcp_blocks_sanitize_inline_html( $m[1] ) );
		}
		return '';
	}
	if ( 'wp-mem/callout' === $name && isset( $block['attrs']['citation'] ) && is_string( $block['attrs']['citation'] ) ) {
		return trim( wp_mem_mcp_blocks_sanitize_inline_html( $block['attrs']['citation'] ) );
	}
	return '';
}

/**
 * Extract child inner blocks from a quote or callout, upgrading legacy HTML paragraphs when needed (#10).
 *
 * @param array<string, mixed> $block Parsed quote or callout block.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_mcp_blocks_extract_container_children( array $block ): array {
	if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
		return array_values( $block['innerBlocks'] );
	}
	$raw   = (string) ( $block['innerHTML'] ?? '' );
	$paras = array();
	if ( preg_match_all( '/<p\b[^>]*>(.*?)<\/p>/is', $raw, $matches ) ) {
		foreach ( $matches[1] as $p_html ) {
			$paras[] = wp_mem_mcp_blocks_build_paragraph( wp_mem_mcp_blocks_sanitize_inline_html( $p_html ) );
		}
	}
	if ( empty( $paras ) && isset( $block['attrs']['text'] ) && is_string( $block['attrs']['text'] ) && '' !== $block['attrs']['text'] ) {
		$paras[] = wp_mem_mcp_blocks_build_paragraph( wp_mem_mcp_blocks_sanitize_inline_html( $block['attrs']['text'] ) );
	}
	if ( empty( $paras ) ) {
		$paras[] = wp_mem_mcp_blocks_build_paragraph( '' );
	}
	return $paras;
}

/**
 * Extract the inner inline HTML from a paragraph, heading, quote, or callout block for transforms.
 *
 * @param array<string, mixed> $block Parsed block.
 * @return string
 */
function wp_mem_mcp_blocks_extract_rich_inner_html( array $block ): string {
	$name = (string) ( $block['blockName'] ?? '' );
	$raw  = (string) ( $block['innerHTML'] ?? '' );

	if ( 'core/paragraph' === $name && preg_match( '/<p\b[^>]*>(.*)<\/p>/is', $raw, $m ) ) {
		return wp_mem_mcp_blocks_sanitize_inline_html( $m[1] );
	}
	if ( 'core/heading' === $name && preg_match( '/<h[1-6]\b[^>]*>(.*)<\/h[1-6]>/is', $raw, $m ) ) {
		return wp_mem_mcp_blocks_sanitize_inline_html( $m[1] );
	}
	if ( 'wp-mem/callout' === $name || 'core/quote' === $name ) {
		$parts = array();
		if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			foreach ( $block['innerBlocks'] as $child ) {
				if ( is_array( $child ) ) {
					$inner = wp_mem_mcp_blocks_extract_rich_inner_html( $child );
					if ( '' !== trim( $inner ) ) {
						$parts[] = $inner;
					}
				}
			}
		}
		if ( empty( $parts ) && preg_match_all( '/<p\b[^>]*>(.*?)<\/p>/is', $raw, $matches ) ) {
			foreach ( $matches[1] as $p ) {
				$parts[] = wp_mem_mcp_blocks_sanitize_inline_html( $p );
			}
		}
		if ( empty( $parts ) && isset( $block['attrs']['text'] ) && is_string( $block['attrs']['text'] ) ) {
			$parts[] = wp_mem_mcp_blocks_sanitize_inline_html( $block['attrs']['text'] );
		}
		$cite = wp_mem_mcp_blocks_extract_citation_html( $block );
		if ( '' !== $cite ) {
			$parts[] = '<cite>' . $cite . '</cite>';
		}
		return implode( '<br />', $parts );
	}

	return wp_mem_mcp_blocks_sanitize_inline_html( $raw );
}

/**
 * Transform one block to a compatible target type, retaining safe inline HTML, citations,
 * nested list hierarchy, ordered flags, and applicable stable IDs (#10).
 *
 * @param array<string, mixed> $block       Source block.
 * @param string               $target_type Target shorthand type.
 * @param array<string, mixed> $options     Optional transform parameters (level, ordered, tone, icon).
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_blocks_transform_single( array $block, string $target_type, array $options = array() ) {
	$from = (string) ( $block['blockName'] ?? '' );

	$compat = array(
		'core/paragraph'   => array( 'heading', 'quote', 'callout', 'list', 'checklist' ),
		'core/heading'     => array( 'paragraph', 'quote', 'callout' ),
		'core/list'        => array( 'checklist', 'list', 'paragraph' ),
		'wp-mem/checklist' => array( 'list' ),
		'core/quote'       => array( 'callout', 'paragraph' ),
		'wp-mem/callout'   => array( 'quote', 'paragraph' ),
	);

	if ( ! isset( $compat[ $from ] ) || ! in_array( $target_type, $compat[ $from ], true ) ) {
		return new WP_Error(
			'wp_mem_incompatible_transform',
			sprintf(
				/* translators: 1: source block name, 2: target block type */
				__( 'Cannot convert %1$s into %2$s.', 'wp-mem' ),
				$from ?: 'unknown',
				$target_type
			),
			array( 'status' => 400 )
		);
	}

	$linkable = function_exists( 'wp_mem_feature_27_get_linkable_blocks' )
		? wp_mem_feature_27_get_linkable_blocks()
		: array( 'core/paragraph', 'core/heading', 'core/list', 'core/quote' );

	$target_name_map = array(
		'paragraph' => 'core/paragraph',
		'heading'   => 'core/heading',
		'list'      => 'core/list',
		'checklist' => 'wp-mem/checklist',
		'quote'     => 'core/quote',
		'callout'   => 'wp-mem/callout',
	);
	$target_name = $target_name_map[ $target_type ];

	$preserved = array();
	$src_attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
	if ( ! empty( $src_attrs['anchor'] ) && is_string( $src_attrs['anchor'] ) ) {
		$preserved['anchor'] = sanitize_html_class( trim( $src_attrs['anchor'] ) );
	}
	if ( ! empty( $src_attrs['wpMemBlockId'] ) && is_string( $src_attrs['wpMemBlockId'] ) && in_array( $target_name, $linkable, true ) ) {
		$preserved['wpMemBlockId'] = sanitize_html_class( trim( $src_attrs['wpMemBlockId'] ) );
	}

	switch ( $target_type ) {
		case 'heading':
			$level = isset( $options['level'] ) ? (int) $options['level'] : 2;
			if ( $level < 1 || $level > 6 ) {
				return new WP_Error( 'wp_mem_invalid_heading_level', __( 'Heading level must be between 1 and 6.', 'wp-mem' ), array( 'status' => 400 ) );
			}
			return wp_mem_mcp_blocks_build_heading( wp_mem_mcp_blocks_extract_rich_inner_html( $block ), $level, $preserved );

		case 'paragraph':
			if ( in_array( $from, array( 'wp-mem/callout', 'core/quote' ), true ) && ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				foreach ( $block['innerBlocks'] as $child ) {
					if ( is_array( $child ) && 'core/paragraph' !== ( $child['blockName'] ?? '' ) ) {
						return new WP_Error(
							'wp_mem_lossy_transform',
							__( 'Cannot convert a block with nested non-paragraph content into a single paragraph without losing structure.', 'wp-mem' ),
							array( 'status' => 400 )
						);
					}
				}
			}
			if ( 'core/list' === $from ) {
				$inner = implode( '<br />', wp_mem_mcp_blocks_extract_list_items_html( $block ) );
			} else {
				$inner = wp_mem_mcp_blocks_extract_rich_inner_html( $block );
			}
			return wp_mem_mcp_blocks_build_paragraph( $inner, $preserved );

		case 'checklist':
			$items = array();
			if ( 'core/list' === $from ) {
				$root_ordered = ! empty( $src_attrs['ordered'] )
					|| false !== stripos( (string) ( $block['innerHTML'] ?? '' ), '<ol' );
				$entries      = wp_mem_mcp_blocks_extract_list_entries( $block, 0, $root_ordered );
				foreach ( $entries as $idx => $entry ) {
					$item = array(
						'id'      => 't' . ( $idx + 1 ),
						'text'    => $entry['text'],
						'checked' => false,
					);
					if ( $entry['depth'] > 0 ) {
						$item['depth'] = $entry['depth'];
						if ( ! empty( $entry['listOrdered'] ) ) {
							$item['listOrdered'] = true;
						}
					}
					$items[] = $item;
				}
				if ( $root_ordered ) {
					$preserved['ordered'] = true;
				}
			} else {
				$items[] = array(
					'id'      => 't1',
					'text'    => wp_mem_mcp_blocks_extract_rich_inner_html( $block ),
					'checked' => false,
				);
			}
			return wp_mem_mcp_blocks_build_checklist( $items, $preserved );

		case 'list':
			if ( 'wp-mem/checklist' === $from ) {
				$ordered   = array_key_exists( 'ordered', $options )
					? (bool) $options['ordered']
					: ! empty( $src_attrs['ordered'] );
				$raw_items = isset( $src_attrs['items'] ) && is_array( $src_attrs['items'] ) ? $src_attrs['items'] : array();
				$entries   = array();
				foreach ( $raw_items as $item ) {
					if ( is_array( $item ) ) {
						$entries[] = array(
							'text'        => wp_mem_mcp_blocks_sanitize_inline_html( (string) ( $item['text'] ?? '' ) ),
							'depth'       => isset( $item['depth'] ) ? (int) $item['depth'] : 0,
							'listOrdered' => ! empty( $item['listOrdered'] ),
						);
					}
				}
				return wp_mem_mcp_blocks_build_list_from_entries( $entries, $ordered, $preserved );
			}
			if ( 'core/list' === $from ) {
				$ordered = isset( $options['ordered'] ) ? (bool) $options['ordered'] : false;
				$entries = wp_mem_mcp_blocks_extract_list_entries( $block );
				return wp_mem_mcp_blocks_build_list_from_entries( $entries, $ordered, $preserved );
			}
			$ordered = isset( $options['ordered'] ) ? (bool) $options['ordered'] : false;
			return wp_mem_mcp_blocks_build_list( array( wp_mem_mcp_blocks_extract_rich_inner_html( $block ) ), $ordered, $preserved );

		case 'callout':
			$default_tone = 'core/quote' === $from ? 'neutral' : 'info';
			$tone         = isset( $options['tone'] ) && '' !== (string) $options['tone'] ? (string) $options['tone'] : $default_tone;
			$icon         = isset( $options['icon'] ) ? (string) $options['icon'] : '';
			foreach ( array( 'backgroundColor', 'textColor' ) as $color_key ) {
				if ( ! empty( $src_attrs[ $color_key ] ) && is_string( $src_attrs[ $color_key ] ) ) {
					$preserved[ $color_key ] = $src_attrs[ $color_key ];
				}
			}
			if ( ! empty( $src_attrs['style']['color'] ) && is_array( $src_attrs['style']['color'] ) ) {
				$preserved['style']['color'] = $src_attrs['style']['color'];
			}
			if ( 'core/quote' === $from ) {
				$children = wp_mem_mcp_blocks_extract_container_children( $block );
				$citation = wp_mem_mcp_blocks_extract_citation_html( $block );
				return wp_mem_mcp_blocks_build_callout( $children, $tone, $icon, $preserved, $citation );
			}
			return wp_mem_mcp_blocks_build_callout( wp_mem_mcp_blocks_extract_rich_inner_html( $block ), $tone, $icon, $preserved );

		case 'quote':
			if ( 'wp-mem/callout' === $from ) {
				$children = wp_mem_mcp_blocks_extract_container_children( $block );
				$citation = wp_mem_mcp_blocks_extract_citation_html( $block );
				return wp_mem_mcp_blocks_build_quote( $children, $citation, $preserved, true );
			}
			return wp_mem_mcp_blocks_build_quote( array( wp_mem_mcp_blocks_extract_rich_inner_html( $block ) ), '', $preserved );
	}

	return new WP_Error( 'wp_mem_incompatible_transform', __( 'Unsupported block transformation.', 'wp-mem' ), array( 'status' => 400 ) );
}

/**
 * Validate that head, body, and foot table sections form a valid non-empty rectangular grid.
 *
 * @param array<int, mixed> $head Header rows.
 * @param array<int, mixed> $body Body rows.
 * @param array<int, mixed> $foot Footer rows.
 * @return array{head:array<int,array<int,string>>,body:array<int,array<int,string>>,foot:array<int,array<int,string>>,columnCount:int}|WP_Error
 */
function wp_mem_mcp_blocks_validate_table_grid( array $head, array $body, array $foot ) {
	if ( empty( $body ) ) {
		return new WP_Error(
			'wp_mem_invalid_table',
			__( 'Table body must contain at least one row.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$expected_cols = null;
	$clean         = array(
		'head' => array(),
		'body' => array(),
		'foot' => array(),
	);

	foreach ( array( 'head' => $head, 'body' => $body, 'foot' => $foot ) as $section => $rows ) {
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || empty( $row ) ) {
				return new WP_Error(
					'wp_mem_invalid_table',
					__( 'Each table row must be a non-empty list of cell strings.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}
			$clean_row = array();
			foreach ( $row as $cell ) {
				if ( ! is_string( $cell ) ) {
					return new WP_Error(
						'wp_mem_invalid_table',
						__( 'Every table cell must be a string.', 'wp-mem' ),
						array( 'status' => 400 )
					);
				}
				$clean_row[] = $cell;
			}
			$col_count = count( $clean_row );
			if ( null === $expected_cols ) {
				$expected_cols = $col_count;
			} elseif ( $col_count !== $expected_cols ) {
				return new WP_Error(
					'wp_mem_invalid_table',
					__( 'All rows across header, body and footer must have the same number of columns.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}
			$clean[ $section ][] = $clean_row;
		}
	}

	if ( null === $expected_cols || $expected_cols < 1 ) {
		return new WP_Error(
			'wp_mem_invalid_table',
			__( 'Table must have at least one column.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$clean['columnCount'] = $expected_cols;
	return $clean;
}

/**
 * Find the checklist block index (0-based among all wp-mem/checklist blocks in document order)
 * corresponding to a top-level block index.
 *
 * @param array<int, array<string, mixed>> $blocks    Top-level blocks.
 * @param int                              $top_index Top-level block index.
 * @return int|WP_Error
 */
function wp_mem_mcp_blocks_checklist_index_for_top_index( array $blocks, int $top_index ) {
	if ( ! isset( $blocks[ $top_index ] ) || 'wp-mem/checklist' !== ( $blocks[ $top_index ]['blockName'] ?? '' ) ) {
		return new WP_Error(
			'wp_mem_not_checklist',
			__( 'The referenced block is not a wp-mem checklist.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$count = 0;
	$walk  = static function ( array $tree ) use ( &$walk, &$count ): void {
		foreach ( $tree as $b ) {
			if ( ! is_array( $b ) ) {
				continue;
			}
			if ( 'wp-mem/checklist' === ( $b['blockName'] ?? '' ) ) {
				++$count;
			}
			if ( ! empty( $b['innerBlocks'] ) && is_array( $b['innerBlocks'] ) ) {
				$walk( $b['innerBlocks'] );
			}
		}
	};

	for ( $i = 0; $i < $top_index; $i++ ) {
		$walk( array( $blocks[ $i ] ) );
	}
	return $count;
}

/**
 * Validate and resolve an insertion index in [0, count($blocks)].
 *
 * @param array<int, array<string, mixed>> $blocks Top-level blocks.
 * @param array<string, mixed>             $input  Input with optional position.
 * @return int|WP_Error
 */
function wp_mem_mcp_blocks_resolve_insert_position( array $blocks, array $input ) {
	$total = count( $blocks );
	if ( ! array_key_exists( 'position', $input ) || null === $input['position'] ) {
		return $total;
	}
	$pos = (int) $input['position'];
	if ( $pos < 0 || $pos > $total ) {
		return new WP_Error(
			'wp_mem_invalid_position',
			__( 'Insert position is out of bounds for the document.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}
	return $pos;
}

/**
 * Shared JSON Schema fragment for a block summary object in ability outputs.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_blocks_summary_schema(): array {
	return wp_mem_mcp_object(
		array(
			'index'       => array( 'type' => 'integer', 'minimum' => 0 ),
			'blockRef'    => wp_mem_mcp_string( 'Unambiguous block identifier for edits and moves.' ),
			'blockId'     => wp_mem_mcp_string( 'Persistent wpMemBlockId when assigned.' ),
			'anchor'      => wp_mem_mcp_string( 'Effective HTML anchor fragment.' ),
			'deepLink'    => wp_mem_mcp_string( 'Direct deep link URL with anchor when available.' ),
			'blockName'   => wp_mem_mcp_string( 'Gutenberg block name (e.g. core/paragraph, wp-mem/checklist).' ),
			'text'        => wp_mem_mcp_string( 'Plain text content (or literal unescaped code for core/code).' ),
			'innerHtml'   => wp_mem_mcp_string( 'Block inner HTML.' ),
			'attrs'       => array( 'type' => 'object', 'description' => 'Structured block attributes.' ),
			'nestedCount' => array( 'type' => 'integer', 'minimum' => 0 ),
			'innerBlocks' => wp_mem_mcp_list( array( 'type' => 'object' ) ),
			'markup'      => wp_mem_mcp_string( 'Serialized Gutenberg block markup when requested.' ),
		)
	);
}

/**
 * Shared input schema properties for selecting one block, a list of blocks, or a contiguous range.
 *
 * @return array<string, array<string, mixed>>
 */
function wp_mem_mcp_blocks_selection_input_properties(): array {
	return array(
		'blockRef'  => wp_mem_mcp_string( 'Single block identifier (wpMemBlockId, anchor, or pos:<index>).' ),
		'blockRefs' => array(
			'type'        => 'array',
			'minItems'    => 1,
			'items'       => wp_mem_mcp_string(),
			'description' => 'Ordered list of distinct top-level block identifiers.',
		),
		'range'     => wp_mem_mcp_object(
			array(
				'startBlockRef' => wp_mem_mcp_string( 'First block identifier in the inclusive range.' ),
				'endBlockRef'   => wp_mem_mcp_string( 'Last block identifier in the inclusive range.' ),
			),
			array( 'startBlockRef', 'endBlockRef' )
		),
	);
}

/**
 * Execute callback for list-block-types (#5, #7).
 *
 * @param array<string, mixed> $input Ability input.
 * @return array<string, mixed>
 */
function wp_mem_mcp_blocks_exec_list_types( array $input ): array {
	$query    = isset( $input['query'] ) ? strtolower( trim( (string) $input['query'] ) ) : '';
	$category = isset( $input['category'] ) ? (string) $input['category'] : 'all';
	$needle   = ltrim( $query, '/' );

	$matched = array();
	foreach ( wp_mem_mcp_blocks_catalog() as $entry ) {
		if ( 'all' !== $category && $entry['category'] !== $category ) {
			continue;
		}
		if ( '' !== $needle ) {
			$haystack = strtolower(
				implode(
					' ',
					array_merge(
						array( $entry['type'], $entry['name'], $entry['title'], $entry['description'], $entry['command'] ),
						$entry['aliases']
					)
				)
			);
			if ( false === strpos( $haystack, $needle ) ) {
				continue;
			}
		}
		$matched[] = $entry;
	}

	return array(
		'query'  => $query,
		'count'  => count( $matched ),
		'blocks' => $matched,
	);
}

/**
 * Execute callback for get-document-blocks (#5, #9, #11, #12, #13, #14).
 *
 * @param array<string, mixed> $input Ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_blocks_exec_get_document_blocks( array $input ) {
	$post = wp_mem_mcp_blocks_get_post( absint( $input['pageId'] ) );
	if ( ! $post ) {
		return new WP_Error( 'wp_mem_document_unavailable', __( 'This page is not available.', 'wp-mem' ), array( 'status' => 403 ) );
	}

	$include_markup = ! array_key_exists( 'includeMarkup', $input ) || (bool) $input['includeMarkup'];
	$top_blocks     = wp_mem_mcp_blocks_parse_top_level( (string) $post->post_content );
	$can_edit       = function_exists( 'wp_mem_document_can_edit' ) ? wp_mem_document_can_edit( $post ) : current_user_can( 'edit_post', $post->ID );
	$version        = wp_mem_mcp_blocks_version( $post );

	if ( isset( $input['blockRef'] ) && '' !== trim( (string) $input['blockRef'] ) ) {
		$idx = wp_mem_mcp_blocks_resolve_ref( $top_blocks, (string) $input['blockRef'] );
		if ( is_wp_error( $idx ) ) {
			return $idx;
		}
		$single = wp_mem_mcp_blocks_summarize( $top_blocks[ $idx ], $idx, $post, $include_markup );
		return array(
			'pageId'     => (int) $post->ID,
			'version'    => $version,
			'canEdit'    => $can_edit,
			'blockCount' => count( $top_blocks ),
			'blocks'     => array( $single ),
		);
	}

	$summaries = array();
	foreach ( $top_blocks as $idx => $block ) {
		$summaries[] = wp_mem_mcp_blocks_summarize( $block, $idx, $post, $include_markup );
	}

	return array(
		'pageId'     => (int) $post->ID,
		'version'    => $version,
		'canEdit'    => $can_edit,
		'blockCount' => count( $summaries ),
		'blocks'     => $summaries,
	);
}

/**
 * Execute callback for insert-block (#5, #7, #13).
 *
 * @param array<string, mixed> $input Ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_blocks_exec_insert_block( array $input ) {
	$post = wp_mem_mcp_blocks_get_post( absint( $input['pageId'] ) );
	if ( ! $post ) {
		return new WP_Error( 'wp_mem_document_forbidden', __( 'You do not have permission to edit this page.', 'wp-mem' ), array( 'status' => 403 ) );
	}

	$stale = wp_mem_mcp_blocks_check_version( $post, $input );
	if ( is_wp_error( $stale ) ) {
		return $stale;
	}

	$new_block = wp_mem_mcp_blocks_build_from_input( $input );
	if ( is_wp_error( $new_block ) ) {
		return $new_block;
	}

	$blocks   = wp_mem_mcp_blocks_parse_top_level( (string) $post->post_content );
	$position = wp_mem_mcp_blocks_resolve_insert_position( $blocks, $input );
	if ( is_wp_error( $position ) ) {
		return $position;
	}

	$seen_ids = array();
	wp_mem_mcp_blocks_collect_seen_ids( $blocks, $seen_ids );
	$linkable = function_exists( 'wp_mem_feature_27_get_linkable_blocks' ) ? wp_mem_feature_27_get_linkable_blocks() : array();
	if ( in_array( $new_block['blockName'], $linkable, true ) ) {
		$new_block['attrs']['wpMemBlockId'] = wp_mem_mcp_blocks_generate_id( $seen_ids );
	}

	array_splice( $blocks, $position, 0, array( $new_block ) );
	$saved = wp_mem_mcp_blocks_save( $post, $blocks );
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}

	$updated_blocks = wp_mem_mcp_blocks_parse_top_level( (string) $saved->post_content );
	$inserted       = isset( $updated_blocks[ $position ] )
		? wp_mem_mcp_blocks_summarize( $updated_blocks[ $position ], $position, $saved, true )
		: wp_mem_mcp_blocks_summarize( $new_block, $position, $saved, true );

	return array(
		'pageId'     => (int) $saved->ID,
		'version'    => wp_mem_mcp_blocks_version( $saved ),
		'insertedAt' => $position,
		'blockCount' => count( $updated_blocks ),
		'block'      => $inserted,
	);
}

/**
 * Execute callback for set-checklist-item (#5).
 *
 * @param array<string, mixed> $input Ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_blocks_exec_set_checklist_item( array $input ) {
	$post = wp_mem_mcp_blocks_get_post( absint( $input['pageId'] ) );
	if ( ! $post ) {
		return new WP_Error( 'wp_mem_document_forbidden', __( 'You do not have permission to edit this page.', 'wp-mem' ), array( 'status' => 403 ) );
	}

	$stale = wp_mem_mcp_blocks_check_version( $post, $input );
	if ( is_wp_error( $stale ) ) {
		return $stale;
	}

	$top_blocks = wp_mem_mcp_blocks_parse_top_level( (string) $post->post_content );
	$item_id    = trim( (string) $input['itemId'] );
	$checked    = (bool) $input['checked'];

	if ( '' === $item_id ) {
		return new WP_Error( 'wp_mem_invalid_item_id', __( 'Checklist itemId cannot be empty.', 'wp-mem' ), array( 'status' => 400 ) );
	}

	$checklist_index = 0;
	if ( isset( $input['blockRef'] ) && '' !== trim( (string) $input['blockRef'] ) ) {
		$top_idx = wp_mem_mcp_blocks_resolve_ref( $top_blocks, (string) $input['blockRef'] );
		if ( is_wp_error( $top_idx ) ) {
			return $top_idx;
		}
		$resolved_cl = wp_mem_mcp_blocks_checklist_index_for_top_index( $top_blocks, $top_idx );
		if ( is_wp_error( $resolved_cl ) ) {
			return $resolved_cl;
		}
		$checklist_index = $resolved_cl;
	} elseif ( isset( $input['checklistIndex'] ) ) {
		$checklist_index = max( 0, (int) $input['checklistIndex'] );
	}

	$current_index = 0;
	$updated       = false;
	if ( function_exists( 'wp_mem_feature_5_update_checklist_in_tree' ) ) {
		$next_blocks = wp_mem_feature_5_update_checklist_in_tree(
			$top_blocks,
			$checklist_index,
			$item_id,
			$checked,
			$current_index,
			$updated
		);
	} else {
		return new WP_Error( 'wp_mem_feature_unavailable', __( 'Checklist block support is not loaded.', 'wp-mem' ), array( 'status' => 500 ) );
	}

	if ( ! $updated ) {
		return new WP_Error(
			'wp_mem_checklist_item_not_found',
			__( 'The checklist item could not be found.', 'wp-mem' ),
			array( 'status' => 404 )
		);
	}

	$saved = wp_mem_mcp_blocks_save( $post, $next_blocks );
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}

	// Locate updated checklist items for structured confirmation.
	$saved_blocks = wp_mem_mcp_blocks_parse_top_level( (string) $saved->post_content );
	$found_items  = array();
	$found_ref    = '';
	$cl_seen      = 0;
	$locate       = static function ( array $tree, bool $is_top ) use ( &$locate, &$cl_seen, $checklist_index, &$found_items, &$found_ref ): void {
		foreach ( $tree as $idx => $b ) {
			if ( ! is_array( $b ) ) {
				continue;
			}
			if ( 'wp-mem/checklist' === ( $b['blockName'] ?? '' ) ) {
				if ( $cl_seen === $checklist_index ) {
					$attrs = wp_mem_mcp_blocks_structured_attrs( $b );
					$found_items = isset( $attrs['items'] ) && is_array( $attrs['items'] ) ? $attrs['items'] : array();
					if ( $is_top ) {
						$found_ref = wp_mem_mcp_blocks_identity( $b, $idx )['blockRef'];
					}
				}
				++$cl_seen;
			}
			if ( ! empty( $b['innerBlocks'] ) && is_array( $b['innerBlocks'] ) ) {
				$locate( $b['innerBlocks'], false );
			}
		}
	};
	$locate( $saved_blocks, true );

	return array(
		'pageId'         => (int) $saved->ID,
		'version'        => wp_mem_mcp_blocks_version( $saved ),
		'blockRef'       => $found_ref,
		'checklistIndex' => $checklist_index,
		'itemId'         => $item_id,
		'checked'        => $checked,
		'items'          => $found_items,
	);
}

/**
 * Execute callback for insert-markdown-blocks (#8).
 *
 * @param array<string, mixed> $input Ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_blocks_exec_insert_markdown( array $input ) {
	$post = wp_mem_mcp_blocks_get_post( absint( $input['pageId'] ) );
	if ( ! $post ) {
		return new WP_Error( 'wp_mem_document_forbidden', __( 'You do not have permission to edit this page.', 'wp-mem' ), array( 'status' => 403 ) );
	}

	$stale = wp_mem_mcp_blocks_check_version( $post, $input );
	if ( is_wp_error( $stale ) ) {
		return $stale;
	}

	$converted = wp_mem_mcp_blocks_markdown_to_blocks( (string) $input['markdown'] );
	if ( is_wp_error( $converted ) ) {
		return $converted;
	}

	$blocks   = wp_mem_mcp_blocks_parse_top_level( (string) $post->post_content );
	$position = wp_mem_mcp_blocks_resolve_insert_position( $blocks, $input );
	if ( is_wp_error( $position ) ) {
		return $position;
	}

	$seen_ids = array();
	wp_mem_mcp_blocks_collect_seen_ids( $blocks, $seen_ids );
	$linkable = function_exists( 'wp_mem_feature_27_get_linkable_blocks' ) ? wp_mem_feature_27_get_linkable_blocks() : array();
	foreach ( $converted as $c_idx => $c_block ) {
		if ( in_array( (string) ( $c_block['blockName'] ?? '' ), $linkable, true ) ) {
			$converted[ $c_idx ]['attrs']['wpMemBlockId'] = wp_mem_mcp_blocks_generate_id( $seen_ids );
		}
	}

	array_splice( $blocks, $position, 0, $converted );
	$saved = wp_mem_mcp_blocks_save( $post, $blocks );
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}

	$updated_blocks = wp_mem_mcp_blocks_parse_top_level( (string) $saved->post_content );
	$inserted_count = count( $converted );
	$inserted_slice = array();
	for ( $i = $position; $i < $position + $inserted_count && isset( $updated_blocks[ $i ] ); $i++ ) {
		$inserted_slice[] = wp_mem_mcp_blocks_summarize( $updated_blocks[ $i ], $i, $saved, true );
	}

	return array(
		'pageId'         => (int) $saved->ID,
		'version'        => wp_mem_mcp_blocks_version( $saved ),
		'insertedAt'     => $position,
		'insertedCount'  => count( $inserted_slice ),
		'blockCount'     => count( $updated_blocks ),
		'insertedBlocks' => $inserted_slice,
	);
}

/**
 * Execute callback for format-inline-text (#6, #24).
 *
 * @param array<string, mixed> $input Ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_blocks_exec_format_inline( array $input ) {
	$post = wp_mem_mcp_blocks_get_post( absint( $input['pageId'] ) );
	if ( ! $post ) {
		return new WP_Error( 'wp_mem_document_forbidden', __( 'You do not have permission to edit this page.', 'wp-mem' ), array( 'status' => 403 ) );
	}

	$stale = wp_mem_mcp_blocks_check_version( $post, $input );
	if ( is_wp_error( $stale ) ) {
		return $stale;
	}

	$action       = (string) ( $input['action'] ?? 'add' );
	$format       = (string) $input['format'];
	$resolved_url = null;
	$target_page  = null;

	$has_url    = isset( $input['url'] ) && '' !== trim( (string) $input['url'] );
	$has_target = isset( $input['targetPageId'] ) && absint( $input['targetPageId'] ) > 0;
	$has_colors = ( isset( $input['color'] ) && '' !== trim( (string) $input['color'] ) )
		|| ( isset( $input['backgroundColor'] ) && '' !== trim( (string) $input['backgroundColor'] ) )
		|| ( isset( $input['textColor'] ) && '' !== trim( (string) $input['textColor'] ) );

	if ( 'link' !== $format && ( $has_url || $has_target ) ) {
		return new WP_Error(
			'wp_mem_unexpected_link_target',
			__( 'url and targetPageId may only be provided when format is "link".', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	if ( 'highlight' !== $format && $has_colors ) {
		return new WP_Error(
			'wp_mem_unexpected_color',
			__( 'color, backgroundColor, and textColor may only be provided when format is "highlight".', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	if ( 'link' === $format && in_array( $action, array( 'add', 'update' ), true ) ) {

		if ( $has_url && $has_target ) {
			return new WP_Error(
				'wp_mem_conflicting_link_target',
				__( 'Provide either url or targetPageId, not both.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		if ( ! $has_url && ! $has_target ) {
			return new WP_Error(
				'wp_mem_missing_link_target',
				__( 'Provide a safe url or readable targetPageId when adding or updating a link.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}

		if ( $has_target ) {
			$target_page = wp_mem_mcp_blocks_get_readable_target_page( absint( $input['targetPageId'] ) );
			if ( ! $target_page ) {
				return new WP_Error(
					'wp_mem_target_unavailable',
					__( 'The target page is not available.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}
			$resolved_url = wp_mem_mcp_blocks_reference( $target_page )['url'];
		} else {
			$validated = wp_mem_mcp_blocks_validate_url( (string) $input['url'] );
			if ( is_wp_error( $validated ) ) {
				return $validated;
			}
			$resolved_url = $validated;
		}
	}

	$blocks = wp_mem_mcp_blocks_parse_top_level( (string) $post->post_content );
	$idx    = wp_mem_mcp_blocks_resolve_ref( $blocks, (string) $input['blockRef'] );
	if ( is_wp_error( $idx ) ) {
		return $idx;
	}

	$applied = wp_mem_mcp_blocks_apply_inline_to_block( $blocks[ $idx ], $input, $resolved_url );
	if ( is_wp_error( $applied ) ) {
		return $applied;
	}

	$saved = wp_mem_mcp_blocks_save( $post, $blocks );
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}

	$updated_blocks = wp_mem_mcp_blocks_parse_top_level( (string) $saved->post_content );
	$summary        = isset( $updated_blocks[ $idx ] )
		? wp_mem_mcp_blocks_summarize( $updated_blocks[ $idx ], $idx, $saved, true )
		: wp_mem_mcp_blocks_summarize( $blocks[ $idx ], $idx, $saved, true );

	return array(
		'pageId'       => (int) $saved->ID,
		'version'      => wp_mem_mcp_blocks_version( $saved ),
		'action'       => $action,
		'format'       => $format,
		'resolvedUrl'  => (string) ( $resolved_url ?? '' ),
		'targetPageId' => $target_page ? (int) $target_page->ID : 0,
		'block'        => $summary,
	);
}

/**
 * Execute callback for move-blocks (#9, #11, #12).
 *
 * @param array<string, mixed> $input Ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_blocks_exec_move_blocks( array $input ) {
	$post = wp_mem_mcp_blocks_get_post( absint( $input['pageId'] ) );
	if ( ! $post ) {
		return new WP_Error( 'wp_mem_document_forbidden', __( 'You do not have permission to edit this page.', 'wp-mem' ), array( 'status' => 403 ) );
	}

	$stale = wp_mem_mcp_blocks_check_version( $post, $input );
	if ( is_wp_error( $stale ) ) {
		return $stale;
	}

	$blocks    = wp_mem_mcp_blocks_parse_top_level( (string) $post->post_content );
	$selection = wp_mem_mcp_blocks_resolve_selection( $blocks, $input );
	if ( is_wp_error( $selection ) ) {
		return $selection;
	}

	$has_to     = array_key_exists( 'toIndex', $input ) && null !== $input['toIndex'];
	$has_before = isset( $input['beforeBlockRef'] ) && '' !== trim( (string) $input['beforeBlockRef'] );
	$has_after  = isset( $input['afterBlockRef'] ) && '' !== trim( (string) $input['afterBlockRef'] );
	$has_dir    = isset( $input['direction'] ) && '' !== (string) $input['direction'];

	if ( 1 !== ( (int) $has_to + (int) $has_before + (int) $has_after + (int) $has_dir ) ) {
		return new WP_Error(
			'wp_mem_invalid_move_target',
			__( 'Specify exactly one destination: toIndex, beforeBlockRef, afterBlockRef, or direction.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	$selected_set = array_fill_keys( $selection, true );
	$moving       = array();
	foreach ( $selection as $idx ) {
		$moving[] = $blocks[ $idx ];
	}

	$remaining         = array();
	$old_to_rem_index  = array();
	foreach ( $blocks as $idx => $block ) {
		if ( isset( $selected_set[ $idx ] ) ) {
			continue;
		}
		$old_to_rem_index[ $idx ] = count( $remaining );
		$remaining[]              = $block;
	}

	$insert_at = 0;
	if ( $has_to ) {
		$to_index = (int) $input['toIndex'];
		if ( $to_index < 0 || $to_index > count( $remaining ) ) {
			return new WP_Error(
				'wp_mem_invalid_position',
				__( 'Destination index is out of bounds.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		$insert_at = $to_index;
	} elseif ( $has_before || $has_after ) {
		$anchor_ref = $has_before ? (string) $input['beforeBlockRef'] : (string) $input['afterBlockRef'];
		$anchor_idx = wp_mem_mcp_blocks_resolve_ref( $blocks, $anchor_ref );
		if ( is_wp_error( $anchor_idx ) ) {
			return $anchor_idx;
		}
		if ( isset( $selected_set[ $anchor_idx ] ) ) {
			return new WP_Error(
				'wp_mem_invalid_move_target',
				__( 'Destination block cannot be inside the moving selection.', 'wp-mem' ),
				array( 'status' => 400 )
			);
		}
		$rem_pos   = $old_to_rem_index[ $anchor_idx ];
		$insert_at = $has_before ? $rem_pos : ( $rem_pos + 1 );
	} else {
		$steps     = isset( $input['steps'] ) ? max( 1, (int) $input['steps'] ) : 1;
		$min_index = min( $selection );
		// Count how many unselected blocks currently precede the first selected block.
		$preceding = 0;
		for ( $i = 0; $i < $min_index; $i++ ) {
			if ( ! isset( $selected_set[ $i ] ) ) {
				++$preceding;
			}
		}
		if ( 'up' === (string) $input['direction'] ) {
			$insert_at = max( 0, $preceding - $steps );
		} else {
			$insert_at = min( count( $remaining ), $preceding + $steps );
		}
	}

	array_splice( $remaining, $insert_at, 0, $moving );
	$saved = wp_mem_mcp_blocks_save( $post, $remaining );
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}

	return array(
		'pageId'     => (int) $saved->ID,
		'version'    => wp_mem_mcp_blocks_version( $saved ),
		'movedCount' => count( $moving ),
		'insertedAt' => $insert_at,
		'blocks'     => wp_mem_mcp_blocks_summarize_all( $saved, false ),
	);
}

/**
 * Execute callback for duplicate-blocks (#9, #12).
 *
 * @param array<string, mixed> $input Ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_blocks_exec_duplicate_blocks( array $input ) {
	$post = wp_mem_mcp_blocks_get_post( absint( $input['pageId'] ) );
	if ( ! $post ) {
		return new WP_Error( 'wp_mem_document_forbidden', __( 'You do not have permission to edit this page.', 'wp-mem' ), array( 'status' => 403 ) );
	}

	$stale = wp_mem_mcp_blocks_check_version( $post, $input );
	if ( is_wp_error( $stale ) ) {
		return $stale;
	}

	$blocks    = wp_mem_mcp_blocks_parse_top_level( (string) $post->post_content );
	$selection = wp_mem_mcp_blocks_resolve_selection( $blocks, $input );
	if ( is_wp_error( $selection ) ) {
		return $selection;
	}

	$has_pos    = array_key_exists( 'position', $input ) && null !== $input['position'];
	$has_before = isset( $input['beforeBlockRef'] ) && '' !== trim( (string) $input['beforeBlockRef'] );
	$has_after  = isset( $input['afterBlockRef'] ) && '' !== trim( (string) $input['afterBlockRef'] );
	if ( (int) $has_pos + (int) $has_before + (int) $has_after > 1 ) {
		return new WP_Error(
			'wp_mem_invalid_position',
			__( 'Provide at most one of position, beforeBlockRef, or afterBlockRef.', 'wp-mem' ),
			array( 'status' => 400 )
		);
	}

	if ( $has_pos ) {
		$insert_at = wp_mem_mcp_blocks_resolve_insert_position( $blocks, $input );
		if ( is_wp_error( $insert_at ) ) {
			return $insert_at;
		}
	} elseif ( $has_before || $has_after ) {
		$anchor_ref = $has_before ? (string) $input['beforeBlockRef'] : (string) $input['afterBlockRef'];
		$anchor_idx = wp_mem_mcp_blocks_resolve_ref( $blocks, $anchor_ref );
		if ( is_wp_error( $anchor_idx ) ) {
			return $anchor_idx;
		}
		$insert_at = $has_before ? $anchor_idx : ( $anchor_idx + 1 );
	} else {
		$insert_at = max( $selection ) + 1;
	}

	$seen_ids = array();
	wp_mem_mcp_blocks_collect_seen_ids( $blocks, $seen_ids );

	$clones = array();
	foreach ( $selection as $idx ) {
		$clones[] = wp_mem_mcp_blocks_clone_fresh_ids( $blocks[ $idx ], $seen_ids );
	}

	array_splice( $blocks, $insert_at, 0, $clones );
	$saved = wp_mem_mcp_blocks_save( $post, $blocks );
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}

	$updated_blocks   = wp_mem_mcp_blocks_parse_top_level( (string) $saved->post_content );
	$duplicated_slice = array();
	for ( $i = $insert_at; $i < $insert_at + count( $clones ) && isset( $updated_blocks[ $i ] ); $i++ ) {
		$duplicated_slice[] = wp_mem_mcp_blocks_summarize( $updated_blocks[ $i ], $i, $saved, true );
	}

	return array(
		'pageId'           => (int) $saved->ID,
		'version'          => wp_mem_mcp_blocks_version( $saved ),
		'insertedAt'       => $insert_at,
		'duplicatedCount'  => count( $duplicated_slice ),
		'blockCount'       => count( $updated_blocks ),
		'duplicatedBlocks' => $duplicated_slice,
	);
}

/**
 * Execute callback for delete-blocks (#9, #12).
 *
 * @param array<string, mixed> $input Ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_blocks_exec_delete_blocks( array $input ) {
	$post = wp_mem_mcp_blocks_get_post( absint( $input['pageId'] ) );
	if ( ! $post ) {
		return new WP_Error( 'wp_mem_document_forbidden', __( 'You do not have permission to edit this page.', 'wp-mem' ), array( 'status' => 403 ) );
	}

	$stale = wp_mem_mcp_blocks_check_version( $post, $input );
	if ( is_wp_error( $stale ) ) {
		return $stale;
	}

	$blocks    = wp_mem_mcp_blocks_parse_top_level( (string) $post->post_content );
	$selection = wp_mem_mcp_blocks_resolve_selection( $blocks, $input );
	if ( is_wp_error( $selection ) ) {
		return $selection;
	}

	$deleted_refs = array();
	foreach ( $selection as $idx ) {
		$deleted_refs[] = wp_mem_mcp_blocks_identity( $blocks[ $idx ], $idx )['blockRef'];
	}

	$delete_set = array_fill_keys( $selection, true );
	$remaining  = array();
	foreach ( $blocks as $idx => $block ) {
		if ( ! isset( $delete_set[ $idx ] ) ) {
			$remaining[] = $block;
		}
	}

	$saved = wp_mem_mcp_blocks_save( $post, $remaining );
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}

	$summaries = wp_mem_mcp_blocks_summarize_all( $saved, false );
	return array(
		'pageId'           => (int) $saved->ID,
		'version'          => wp_mem_mcp_blocks_version( $saved ),
		'deletedCount'     => count( $deleted_refs ),
		'deletedBlockRefs' => $deleted_refs,
		'blockCount'       => count( $summaries ),
		'blocks'           => $summaries,
	);
}

/**
 * Execute callback for transform-block (#10).
 *
 * @param array<string, mixed> $input Ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_blocks_exec_transform_block( array $input ) {
	$post = wp_mem_mcp_blocks_get_post( absint( $input['pageId'] ) );
	if ( ! $post ) {
		return new WP_Error( 'wp_mem_document_forbidden', __( 'You do not have permission to edit this page.', 'wp-mem' ), array( 'status' => 403 ) );
	}

	$stale = wp_mem_mcp_blocks_check_version( $post, $input );
	if ( is_wp_error( $stale ) ) {
		return $stale;
	}

	$blocks = wp_mem_mcp_blocks_parse_top_level( (string) $post->post_content );
	$idx    = wp_mem_mcp_blocks_resolve_ref( $blocks, (string) $input['blockRef'] );
	if ( is_wp_error( $idx ) ) {
		return $idx;
	}

	$from_name   = (string) ( $blocks[ $idx ]['blockName'] ?? '' );
	$transformed = wp_mem_mcp_blocks_transform_single( $blocks[ $idx ], (string) $input['targetType'], $input );
	if ( is_wp_error( $transformed ) ) {
		return $transformed;
	}

	$blocks[ $idx ] = $transformed;
	$saved          = wp_mem_mcp_blocks_save( $post, $blocks );
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}

	$updated_blocks = wp_mem_mcp_blocks_parse_top_level( (string) $saved->post_content );
	$summary        = isset( $updated_blocks[ $idx ] )
		? wp_mem_mcp_blocks_summarize( $updated_blocks[ $idx ], $idx, $saved, true )
		: wp_mem_mcp_blocks_summarize( $transformed, $idx, $saved, true );

	return array(
		'pageId'        => (int) $saved->ID,
		'version'       => wp_mem_mcp_blocks_version( $saved ),
		'fromBlockName' => $from_name,
		'toBlockName'   => (string) $summary['blockName'],
		'block'         => $summary,
	);
}

/**
 * Execute callback for edit-table-block (#14).
 *
 * @param array<string, mixed> $input Ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_blocks_exec_edit_table( array $input ) {
	$post = wp_mem_mcp_blocks_get_post( absint( $input['pageId'] ) );
	if ( ! $post ) {
		return new WP_Error( 'wp_mem_document_forbidden', __( 'You do not have permission to edit this page.', 'wp-mem' ), array( 'status' => 403 ) );
	}

	$stale = wp_mem_mcp_blocks_check_version( $post, $input );
	if ( is_wp_error( $stale ) ) {
		return $stale;
	}

	$operation = (string) $input['operation'];
	$blocks    = wp_mem_mcp_blocks_parse_top_level( (string) $post->post_content );

	if ( 'create' === $operation ) {
		$head    = isset( $input['head'] ) && is_array( $input['head'] ) ? $input['head'] : array();
		$body    = isset( $input['body'] ) && is_array( $input['body'] ) ? $input['body'] : array();
		$foot    = isset( $input['foot'] ) && is_array( $input['foot'] ) ? $input['foot'] : array();
		$caption = isset( $input['caption'] ) ? (string) $input['caption'] : '';

		$grid = wp_mem_mcp_blocks_validate_table_grid( $head, $body, $foot );
		if ( is_wp_error( $grid ) ) {
			return $grid;
		}

		$position = wp_mem_mcp_blocks_resolve_insert_position( $blocks, $input );
		if ( is_wp_error( $position ) ) {
			return $position;
		}

		$attrs = array();
		if ( isset( $input['anchor'] ) && '' !== trim( (string) $input['anchor'] ) ) {
			$attrs['anchor'] = sanitize_html_class( trim( (string) $input['anchor'] ) );
		}
		$seen_ids = array();
		wp_mem_mcp_blocks_collect_seen_ids( $blocks, $seen_ids );
		$linkable = function_exists( 'wp_mem_feature_27_get_linkable_blocks' ) ? wp_mem_feature_27_get_linkable_blocks() : array();
		if ( in_array( 'core/table', $linkable, true ) ) {
			$attrs['wpMemBlockId'] = wp_mem_mcp_blocks_generate_id( $seen_ids );
		}
		$table_block = wp_mem_mcp_blocks_build_table( $grid['head'], $grid['body'], $grid['foot'], $caption, $attrs );
		array_splice( $blocks, $position, 0, array( $table_block ) );
		$target_idx = $position;
	} else {
		if ( ! isset( $input['blockRef'] ) || '' === trim( (string) $input['blockRef'] ) ) {
			return new WP_Error( 'wp_mem_missing_block_ref', __( 'blockRef is required for table edits.', 'wp-mem' ), array( 'status' => 400 ) );
		}
		$target_idx = wp_mem_mcp_blocks_resolve_ref( $blocks, (string) $input['blockRef'] );
		if ( is_wp_error( $target_idx ) ) {
			return $target_idx;
		}
		if ( 'core/table' !== ( $blocks[ $target_idx ]['blockName'] ?? '' ) ) {
			return new WP_Error( 'wp_mem_not_table', __( 'The referenced block is not a table block.', 'wp-mem' ), array( 'status' => 400 ) );
		}

		$existing = wp_mem_mcp_blocks_parse_table( $blocks[ $target_idx ] );
		$head     = $existing['head'];
		$body     = $existing['body'];
		$foot     = $existing['foot'];
		$caption  = $existing['caption'];
		$col_cnt  = $existing['columnCount'];
		$attrs    = isset( $blocks[ $target_idx ]['attrs'] ) && is_array( $blocks[ $target_idx ]['attrs'] )
			? $blocks[ $target_idx ]['attrs']
			: array();

		switch ( $operation ) {
			case 'replace':
				$head    = isset( $input['head'] ) && is_array( $input['head'] ) ? $input['head'] : array();
				$body    = isset( $input['body'] ) && is_array( $input['body'] ) ? $input['body'] : array();
				$foot    = isset( $input['foot'] ) && is_array( $input['foot'] ) ? $input['foot'] : array();
				$caption = array_key_exists( 'caption', $input ) ? (string) $input['caption'] : $caption;
				break;

			case 'insert-row':
				$section = isset( $input['section'] ) ? (string) $input['section'] : 'body';
				if ( ! in_array( $section, array( 'head', 'body', 'foot' ), true ) ) {
					return new WP_Error( 'wp_mem_invalid_table', __( 'Invalid table section.', 'wp-mem' ), array( 'status' => 400 ) );
				}
				if ( ! isset( $input['cells'] ) || ! is_array( $input['cells'] ) || count( $input['cells'] ) !== $col_cnt ) {
					return new WP_Error(
						'wp_mem_invalid_table',
						__( 'Inserted row cell count must match the table column count.', 'wp-mem' ),
						array( 'status' => 400 )
					);
				}
				$new_row = array();
				foreach ( $input['cells'] as $cell ) {
					if ( ! is_string( $cell ) ) {
						return new WP_Error( 'wp_mem_invalid_table', __( 'Every table cell must be a string.', 'wp-mem' ), array( 'status' => 400 ) );
					}
					$new_row[] = $cell;
				}
				$sec_rows = ${$section};
				$row_idx  = array_key_exists( 'rowIndex', $input ) && null !== $input['rowIndex'] ? (int) $input['rowIndex'] : count( $sec_rows );
				if ( $row_idx < 0 || $row_idx > count( $sec_rows ) ) {
					return new WP_Error( 'wp_mem_invalid_table', __( 'Row index is out of bounds.', 'wp-mem' ), array( 'status' => 400 ) );
				}
				array_splice( $sec_rows, $row_idx, 0, array( $new_row ) );
				${$section} = $sec_rows;
				break;

			case 'delete-row':
				$section = isset( $input['section'] ) ? (string) $input['section'] : 'body';
				if ( ! in_array( $section, array( 'head', 'body', 'foot' ), true ) ) {
					return new WP_Error( 'wp_mem_invalid_table', __( 'Invalid table section.', 'wp-mem' ), array( 'status' => 400 ) );
				}
				$sec_rows = ${$section};
				if ( ! array_key_exists( 'rowIndex', $input ) || null === $input['rowIndex'] ) {
					return new WP_Error( 'wp_mem_invalid_table', __( 'rowIndex is required for delete-row.', 'wp-mem' ), array( 'status' => 400 ) );
				}
				$row_idx = (int) $input['rowIndex'];
				if ( $row_idx < 0 || $row_idx >= count( $sec_rows ) ) {
					return new WP_Error( 'wp_mem_invalid_table', __( 'Row index is out of bounds.', 'wp-mem' ), array( 'status' => 400 ) );
				}
				if ( 'body' === $section && count( $sec_rows ) <= 1 ) {
					return new WP_Error( 'wp_mem_invalid_table', __( 'Cannot delete the last remaining body row.', 'wp-mem' ), array( 'status' => 400 ) );
				}
				array_splice( $sec_rows, $row_idx, 1 );
				${$section} = $sec_rows;
				break;

			case 'insert-column':
				$col_idx = array_key_exists( 'columnIndex', $input ) && null !== $input['columnIndex'] ? (int) $input['columnIndex'] : $col_cnt;
				if ( $col_idx < 0 || $col_idx > $col_cnt ) {
					return new WP_Error( 'wp_mem_invalid_table', __( 'Column index is out of bounds.', 'wp-mem' ), array( 'status' => 400 ) );
				}
				$insert_col_section = static function ( array $rows, ?array $values, int $at ) {
					if ( null !== $values && count( $values ) !== count( $rows ) ) {
						return new WP_Error( 'wp_mem_invalid_table', __( 'Column cell list length must match section row count.', 'wp-mem' ), array( 'status' => 400 ) );
					}
					foreach ( $rows as $r_idx => $row ) {
						$val = null !== $values ? (string) $values[ $r_idx ] : '';
						array_splice( $row, $at, 0, array( $val ) );
						$rows[ $r_idx ] = $row;
					}
					return $rows;
				};
				$head_vals = isset( $input['headCells'] ) && is_array( $input['headCells'] ) ? $input['headCells'] : null;
				$body_vals = isset( $input['bodyCells'] ) && is_array( $input['bodyCells'] ) ? $input['bodyCells'] : null;
				$foot_vals = isset( $input['footCells'] ) && is_array( $input['footCells'] ) ? $input['footCells'] : null;

				$head = $insert_col_section( $head, $head_vals, $col_idx );
				if ( is_wp_error( $head ) ) {
					return $head;
				}
				$body = $insert_col_section( $body, $body_vals, $col_idx );
				if ( is_wp_error( $body ) ) {
					return $body;
				}
				$foot = $insert_col_section( $foot, $foot_vals, $col_idx );
				if ( is_wp_error( $foot ) ) {
					return $foot;
				}
				break;

			case 'delete-column':
				if ( ! array_key_exists( 'columnIndex', $input ) || null === $input['columnIndex'] ) {
					return new WP_Error( 'wp_mem_invalid_table', __( 'columnIndex is required for delete-column.', 'wp-mem' ), array( 'status' => 400 ) );
				}
				$col_idx = (int) $input['columnIndex'];
				if ( $col_cnt <= 1 ) {
					return new WP_Error( 'wp_mem_invalid_table', __( 'Cannot delete the last remaining column.', 'wp-mem' ), array( 'status' => 400 ) );
				}
				if ( $col_idx < 0 || $col_idx >= $col_cnt ) {
					return new WP_Error( 'wp_mem_invalid_table', __( 'Column index is out of bounds.', 'wp-mem' ), array( 'status' => 400 ) );
				}
				$drop_col = static function ( array $rows, int $at ): array {
					foreach ( $rows as $r_idx => $row ) {
						array_splice( $row, $at, 1 );
						$rows[ $r_idx ] = $row;
					}
					return $rows;
				};
				$head = $drop_col( $head, $col_idx );
				$body = $drop_col( $body, $col_idx );
				$foot = $drop_col( $foot, $col_idx );
				break;

			case 'update-cell':
				$section = isset( $input['section'] ) ? (string) $input['section'] : 'body';
				if ( ! in_array( $section, array( 'head', 'body', 'foot' ), true ) ) {
					return new WP_Error( 'wp_mem_invalid_table', __( 'Invalid table section.', 'wp-mem' ), array( 'status' => 400 ) );
				}
				if ( ! array_key_exists( 'rowIndex', $input ) || ! array_key_exists( 'columnIndex', $input ) || ! array_key_exists( 'value', $input ) ) {
					return new WP_Error( 'wp_mem_invalid_table', __( 'rowIndex, columnIndex, and value are required for update-cell.', 'wp-mem' ), array( 'status' => 400 ) );
				}
				$r_idx = (int) $input['rowIndex'];
				$c_idx = (int) $input['columnIndex'];
				$sec   = ${$section};
				if ( ! isset( $sec[ $r_idx ][ $c_idx ] ) ) {
					return new WP_Error( 'wp_mem_invalid_table', __( 'Target cell coordinates are out of bounds.', 'wp-mem' ), array( 'status' => 400 ) );
				}
				$sec[ $r_idx ][ $c_idx ] = (string) $input['value'];
				${$section}              = $sec;
				break;

			default:
				return new WP_Error( 'wp_mem_invalid_table_op', __( 'Unsupported table operation.', 'wp-mem' ), array( 'status' => 400 ) );
		}

		$grid = wp_mem_mcp_blocks_validate_table_grid( $head, $body, $foot );
		if ( is_wp_error( $grid ) ) {
			return $grid;
		}
		$blocks[ $target_idx ] = wp_mem_mcp_blocks_build_table( $grid['head'], $grid['body'], $grid['foot'], $caption, $attrs );
	}

	$saved = wp_mem_mcp_blocks_save( $post, $blocks );
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}

	$updated_blocks = wp_mem_mcp_blocks_parse_top_level( (string) $saved->post_content );
	$summary        = wp_mem_mcp_blocks_summarize( $updated_blocks[ $target_idx ], $target_idx, $saved, true );
	$parsed_table   = wp_mem_mcp_blocks_parse_table( $updated_blocks[ $target_idx ] );

	return array(
		'pageId'   => (int) $saved->ID,
		'version'  => wp_mem_mcp_blocks_version( $saved ),
		'blockRef' => (string) $summary['blockRef'],
		'table'    => $parsed_table,
		'block'    => $summary,
	);
}

/**
 * Execute callback for search-link-targets (#24, #25).
 *
 * Returns only readable, non-trashed workspace pages for internal links or standalone references.
 *
 * @param array<string, mixed> $input Ability input.
 * @return array<string, mixed>
 */
function wp_mem_mcp_blocks_exec_search_link_targets( array $input ): array {
	if ( function_exists( 'wp_mem_feature_24_search_link_targets' ) ) {
		$shared = wp_mem_feature_24_search_link_targets(
			array(
				'query'         => isset( $input['query'] ) ? (string) $input['query'] : '',
				'limit'         => isset( $input['limit'] ) ? (int) $input['limit'] : 20,
				'excludePageId' => isset( $input['excludePageId'] ) ? absint( $input['excludePageId'] ) : 0,
			)
		);
		$pages  = array();
		foreach ( $shared['pages'] as $item ) {
			$pages[] = array(
				'id'     => (int) $item['id'],
				'title'  => (string) $item['title'],
				'url'    => (string) $item['url'],
				'status' => (string) $item['status'],
			);
		}
		return array(
			'query' => (string) $shared['query'],
			'count' => count( $pages ),
			'pages' => $pages,
		);
	}

	$query   = isset( $input['query'] ) ? trim( (string) $input['query'] ) : '';
	$limit   = isset( $input['limit'] ) ? max( 1, min( 50, (int) $input['limit'] ) ) : 20;
	$exclude = isset( $input['excludePageId'] ) ? absint( $input['excludePageId'] ) : 0;

	$args = array(
		'post_type'              => 'page',
		'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future' ),
		'posts_per_page'         => 100,
		'orderby'                => 'title',
		'order'                  => 'ASC',
		'no_found_rows'          => true,
		'update_post_meta_cache' => false,
		'update_post_term_cache' => false,
	);
	if ( '' !== $query ) {
		$args['s'] = $query;
	}

	$wp_query = new WP_Query( $args );
	$results  = array();
	$needle   = strtolower( $query );

	foreach ( $wp_query->posts as $candidate ) {
		if ( ! ( $candidate instanceof WP_Post ) ) {
			continue;
		}
		if ( $exclude > 0 && (int) $candidate->ID === $exclude ) {
			continue;
		}
		$readable = wp_mem_mcp_blocks_get_readable_target_page( (int) $candidate->ID );
		if ( ! $readable ) {
			continue;
		}

		$title = function_exists( 'wp_mem_document_safe_title' )
			? wp_mem_document_safe_title( $readable )
			: wp_strip_all_tags( (string) $readable->post_title );

		if ( '' !== $needle && false === stripos( $title, $needle ) && false === stripos( (string) $readable->post_name, $needle ) ) {
			continue;
		}

		$results[] = array(
			'id'     => (int) $readable->ID,
			'title'  => $title,
			'url'    => wp_mem_mcp_blocks_reference( $readable )['url'],
			'status' => (string) $readable->post_status,
		);

		if ( count( $results ) >= $limit ) {
			break;
		}
	}

	return array(
		'query' => $query,
		'count' => count( $results ),
		'pages' => $results,
	);
}

/**
 * Execute callback for insert-page-reference (#25).
 *
 * @param array<string, mixed> $input Ability input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_blocks_exec_insert_page_reference( array $input ) {
	$post = wp_mem_mcp_blocks_get_post( absint( $input['pageId'] ) );
	if ( ! $post ) {
		return new WP_Error( 'wp_mem_document_forbidden', __( 'You do not have permission to edit this page.', 'wp-mem' ), array( 'status' => 403 ) );
	}

	$stale = wp_mem_mcp_blocks_check_version( $post, $input );
	if ( is_wp_error( $stale ) ) {
		return $stale;
	}

	$target = wp_mem_mcp_blocks_get_readable_target_page( absint( $input['targetPageId'] ) );
	if ( ! $target ) {
		return new WP_Error(
			'wp_mem_target_unavailable',
			__( 'The target page is not available.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	$kind             = $input['kind'] ?? 'page-link';
	$reference        = wp_mem_mcp_blocks_reference( $target );
	$url              = $reference['url'];
	$has_custom_label = isset( $input['label'] ) && '' !== trim( (string) $input['label'] );
	$label            = $has_custom_label
		? sanitize_text_field( (string) $input['label'] )
		: $reference['label'];

	if ( 'button' === $kind ) {
		$ref_block = wp_mem_mcp_blocks_build_button( $url, $label, $target, ! $has_custom_label );
	} elseif ( 'page-link' === $kind ) {
		$ref_block = wp_mem_mcp_blocks_build_page_link( $target, $url, $label, ! $has_custom_label );
	} else {
		return new WP_Error( 'wp_mem_invalid_reference_kind', __( 'Unsupported standalone reference kind.', 'wp-mem' ), array( 'status' => 400 ) );
	}

	$blocks   = wp_mem_mcp_blocks_parse_top_level( (string) $post->post_content );
	$position = wp_mem_mcp_blocks_resolve_insert_position( $blocks, $input );
	if ( is_wp_error( $position ) ) {
		return $position;
	}

	array_splice( $blocks, $position, 0, array( $ref_block ) );
	$saved = wp_mem_mcp_blocks_save( $post, $blocks );
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}

	$updated_blocks = wp_mem_mcp_blocks_parse_top_level( (string) $saved->post_content );
	$summary        = wp_mem_mcp_blocks_summarize( $updated_blocks[ $position ], $position, $saved, true );

	return array(
		'pageId'       => (int) $saved->ID,
		'version'      => wp_mem_mcp_blocks_version( $saved ),
		'insertedAt'   => $position,
		'kind'         => $kind,
		'targetPageId' => (int) $target->ID,
		'label'        => $label,
		'url'          => $url,
		'blockCount'   => count( $updated_blocks ),
		'block'        => $summary,
	);
}

// ============================================================================
// Ability registrations
// ============================================================================

wp_mem_mcp_register(
	'list-block-types',
	array( 5, 7 ),
	'List workspace block types and slash commands',
	'Discover the supported wp-mem workspace blocks (headings, lists, checklists, toggles, quotes, dividers, callouts, code, tables, page references) and search their slash command aliases.',
	'read',
	array(
		'query'    => wp_mem_mcp_string( 'Optional search filter matched against block names, titles, descriptions, and slash command aliases (with or without leading /).' ),
		'category' => wp_mem_mcp_string( 'Optional block category filter.', array( 'all', 'text', 'design', 'widgets' ) ),
	),
	array(),
	'wp_mem_mcp_blocks_exec_list_types',
	null,
	array(
		'query'  => wp_mem_mcp_string( 'Normalized search query.' ),
		'count'  => array( 'type' => 'integer', 'minimum' => 0 ),
		'blocks' => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'type'              => wp_mem_mcp_string( 'Short workspace block type identifier.' ),
					'name'              => wp_mem_mcp_string( 'Full Gutenberg block name.' ),
					'title'             => wp_mem_mcp_string( 'Human-readable block label.' ),
					'description'       => wp_mem_mcp_string( 'Block purpose.' ),
					'category'          => wp_mem_mcp_string( 'Block category.' ),
					'command'           => wp_mem_mcp_string( 'Primary slash command.' ),
					'aliases'           => wp_mem_mcp_list( wp_mem_mcp_string() ),
					'linkable'          => array( 'type' => 'boolean' ),
					'supportsInline'    => array( 'type' => 'boolean' ),
					'convertibleTo'     => wp_mem_mcp_list( wp_mem_mcp_string() ),
					'attributesSummary' => wp_mem_mcp_string( 'Supported input parameters.' ),
				)
			)
		),
	)
);

wp_mem_mcp_register(
	'get-document-blocks',
	array( 5, 9, 11, 12, 13, 14 ),
	'Read identified blocks of a document',
	'Editors can read the ordered top-level blocks of a wp-mem document with stable block references, anchors, deep links, structured attributes (checklist items, callout tone, literal code text, table sections), serialized markup for copying, and a content version token for stale-change checks. Use get-document for a reader’s rendered content.',
	'read',
	array(
		'pageId'        => wp_mem_mcp_id( 'Document ID to inspect.' ),
		'blockRef'      => wp_mem_mcp_string( 'Optional single block identifier (wpMemBlockId, anchor, or pos:<index>) to read or copy.' ),
		'includeMarkup' => array(
			'type'        => 'boolean',
			'description' => 'Include serialized Gutenberg block markup for copying (defaults to true).',
		),
	),
	array( 'pageId' ),
	'wp_mem_mcp_blocks_exec_get_document_blocks',
	'wp_mem_mcp_blocks_can_edit',
	array(
		'pageId'     => wp_mem_mcp_id(),
		'version'    => wp_mem_mcp_string( 'SHA-256 content version token to pass to mutations for stale-change detection.' ),
		'canEdit'    => array( 'type' => 'boolean' ),
		'blockCount' => array( 'type' => 'integer', 'minimum' => 0 ),
		'blocks'     => wp_mem_mcp_list( wp_mem_mcp_blocks_summary_schema() ),
	)
);

wp_mem_mcp_register(
	'insert-block',
	array( 5, 7, 13 ),
	'Insert a structured block or slash command block',
	'Insert a supported Gutenberg or wp-mem block (paragraph, heading, list, checklist, details toggle, quote, separator, callout, or escaped code snippet) by structured type or slash command alias at an optional position. Fails without saving on unknown commands, out-of-bounds positions, or stale versions.',
	'write',
	array(
		'pageId'         => wp_mem_mcp_id( 'Editable document ID.' ),
		'version'        => wp_mem_mcp_string( 'Optional content version from get-document-blocks to reject stale edits.' ),
		'type'           => wp_mem_mcp_string(
			'Structured workspace block type (provide type or command).',
			array( 'paragraph', 'heading', 'list', 'checklist', 'details', 'quote', 'separator', 'callout', 'code' )
		),
		'command'        => wp_mem_mcp_string( 'Slash command or alias (e.g. /quote, /checklist, /h2, /callout, /code, /toggle, /divider).' ),
		'position'       => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Optional 0-based insertion index; appends when omitted.' ),
		'anchor'         => wp_mem_mcp_string( 'Optional manual HTML anchor identifier.' ),
		'text'           => wp_mem_mcp_string( 'Plain text for paragraph, heading, quote, callout, or summary fallback.' ),
		'level'          => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 6, 'description' => 'Heading level 1-6 (defaults to 2 or slash alias level).' ),
		'ordered'        => array( 'type' => 'boolean', 'description' => 'Ordered list flag for list blocks.' ),
		'items'          => wp_mem_mcp_list( wp_mem_mcp_string( 'Plain-text item for list or unchecked checklist item.' ) ),
		'checklistItems'  => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'id'          => wp_mem_mcp_string( 'Optional stable item ID such as t1.' ),
					'text'        => wp_mem_mcp_string( 'Task label text.' ),
					'checked'     => array( 'type' => 'boolean', 'description' => 'Initial completion state.' ),
					'depth'       => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => 5, 'description' => 'Optional nesting depth (0-5).' ),
					'listOrdered' => array( 'type' => 'boolean', 'description' => 'Whether a nested sublist originated from an ordered list.' ),
				),
				array( 'text' )
			)
		),
		'summary'         => wp_mem_mcp_string( 'Toggle summary text for details blocks.' ),
		'body'            => wp_mem_mcp_list( wp_mem_mcp_string( 'Inner paragraph text lines for details, quote, or callout blocks.' ) ),
		'open'            => array( 'type' => 'boolean', 'description' => 'Whether a details toggle starts open.' ),
		'citation'        => wp_mem_mcp_string( 'Optional citation text for quote or callout blocks.' ),
		'tone'            => wp_mem_mcp_string( 'Callout tone.', array( 'info', 'warning', 'success', 'danger', 'neutral' ) ),
		'icon'            => wp_mem_mcp_string( 'Callout icon.', array( 'info', 'alert', 'check', 'note' ) ),
		'backgroundColor' => wp_mem_mcp_string( 'Optional WordPress palette slug or safe CSS color for callout background.' ),
		'textColor'       => wp_mem_mcp_string( 'Optional WordPress palette slug or safe CSS color for callout text.' ),
		'code'            => wp_mem_mcp_string( 'Literal code text for code blocks; whitespace, angle brackets and entities are preserved verbatim.' ),
	),
	array( 'pageId' ),
	'wp_mem_mcp_blocks_exec_insert_block',
	'wp_mem_mcp_blocks_can_edit',
	array(
		'pageId'     => wp_mem_mcp_id(),
		'version'    => wp_mem_mcp_string(),
		'insertedAt' => array( 'type' => 'integer', 'minimum' => 0 ),
		'blockCount' => array( 'type' => 'integer', 'minimum' => 0 ),
		'block'      => wp_mem_mcp_blocks_summary_schema(),
	)
);

wp_mem_mcp_register(
	'set-checklist-item',
	array( 5 ),
	'Set a checklist item state',
	'Mark a wp-mem checklist item as checked or unchecked on an editable document without disturbing surrounding blocks or items. Returns the updated checklist items and content version.',
	'set',
	array(
		'pageId'         => wp_mem_mcp_id( 'Editable document ID.' ),
		'blockRef'       => wp_mem_mcp_string( 'Optional top-level block identifier for the checklist block.' ),
		'checklistIndex' => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Zero-based checklist block index when blockRef is omitted (defaults to 0).' ),
		'itemId'         => wp_mem_mcp_string( 'Checklist item identifier such as t1.' ),
		'checked'        => array( 'type' => 'boolean', 'description' => 'Desired checked state.' ),
		'version'        => wp_mem_mcp_string( 'Optional content version token for stale-change detection.' ),
	),
	array( 'pageId', 'itemId', 'checked' ),
	'wp_mem_mcp_blocks_exec_set_checklist_item',
	'wp_mem_mcp_blocks_can_edit',
	array(
		'pageId'         => wp_mem_mcp_id(),
		'version'        => wp_mem_mcp_string(),
		'blockRef'       => wp_mem_mcp_string(),
		'checklistIndex' => array( 'type' => 'integer', 'minimum' => 0 ),
		'itemId'         => wp_mem_mcp_string(),
		'checked'        => array( 'type' => 'boolean' ),
		'items'          => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'id'          => wp_mem_mcp_string(),
					'text'        => wp_mem_mcp_string(),
					'html'        => wp_mem_mcp_string(),
					'checked'     => array( 'type' => 'boolean' ),
					'depth'       => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => 5 ),
					'listOrdered' => array( 'type' => 'boolean' ),
				)
			)
		),
	)
);

wp_mem_mcp_register(
	'insert-markdown-blocks',
	array( 8 ),
	'Insert blocks from Markdown shortcuts',
	'Convert Markdown prefixes (# headings, - bullet lists, 1. numbered lists, - [ ] / - [x] / [] / [x] task checklists, > quotes) into editable Gutenberg blocks at a requested position while keeping non-markers (such as ##NoSpace, inline [] markers, or escaped \\[] markers) literal and preserving existing blocks. Note: > creates a Quote in WordPress; use insert-block with /toggle or type "details" for collapsible toggles.',
	'write',
	array(
		'pageId'   => wp_mem_mcp_id( 'Editable document ID.' ),
		'markdown' => wp_mem_mcp_string( 'Markdown text to convert into editable Gutenberg blocks.' ),
		'position' => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Optional 0-based insertion index; appends when omitted.' ),
		'version'  => wp_mem_mcp_string( 'Optional content version token for stale-change detection.' ),
	),
	array( 'pageId', 'markdown' ),
	'wp_mem_mcp_blocks_exec_insert_markdown',
	'wp_mem_mcp_blocks_can_edit',
	array(
		'pageId'         => wp_mem_mcp_id(),
		'version'        => wp_mem_mcp_string(),
		'insertedAt'     => array( 'type' => 'integer', 'minimum' => 0 ),
		'insertedCount'  => array( 'type' => 'integer', 'minimum' => 0 ),
		'blockCount'     => array( 'type' => 'integer', 'minimum' => 0 ),
		'insertedBlocks' => wp_mem_mcp_list( wp_mem_mcp_blocks_summary_schema() ),
	)
);

wp_mem_mcp_register(
	'format-inline-text',
	array( 6, 24 ),
	'Format inline text styles, code, or links',
	'Add, update, or remove bold, italic, highlight, inline code, external safe links, or internal workspace page links on a specified text selection within a rich-text block without rewriting surrounding markup. Rejects unsafe URLs, inaccessible page targets, and stale selections; updates page backlinks automatically on save.',
	'write',
	array(
		'pageId'       => wp_mem_mcp_id( 'Editable document ID.' ),
		'blockRef'     => wp_mem_mcp_string( 'Target rich-text block identifier (wpMemBlockId, anchor, or pos:<index>).' ),
		'action'       => wp_mem_mcp_string( 'Inline edit action.', array( 'add', 'update', 'remove' ) ),
		'format'       => wp_mem_mcp_string( 'Inline format to apply, update, or remove.', array( 'bold', 'italic', 'highlight', 'code', 'link' ) ),
		'text'         => wp_mem_mcp_string( 'Exact visible text phrase to target (also verified against start/end if both are given).' ),
		'occurrence'   => array( 'type' => 'integer', 'minimum' => 1, 'description' => '1-based occurrence of text when targeting by phrase (defaults to 1).' ),
		'start'        => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Optional 0-based UTF-8 start offset in the block plain text.' ),
		'end'          => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Optional exclusive UTF-8 end offset in the block plain text.' ),
		'url'          => wp_mem_mcp_string( 'Safe destination URL (http, https, mailto, tel, or relative path) when adding or updating an external link.' ),
		'targetPageId' => wp_mem_mcp_id( 'Readable workspace page ID when adding or retargeting an internal page link.' ),
		'newTab'       => array( 'type' => 'boolean', 'description' => 'Optional flag to open a link in a new tab with rel="noopener noreferrer".' ),
		'color'           => wp_mem_mcp_string( 'Optional CSS highlight background color or WordPress palette slug for highlight format.' ),
		'backgroundColor' => wp_mem_mcp_string( 'Optional CSS highlight background color or WordPress palette slug for highlight format.' ),
		'textColor'       => wp_mem_mcp_string( 'Optional foreground text color (WordPress palette slug or safe CSS color) for highlight format; omit color/backgroundColor for text-color-only marks.' ),
		'itemIndex'    => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Optional 0-based inner item index for list, quote, or checklist blocks.' ),
		'itemId'       => wp_mem_mcp_string( 'Optional checklist item ID when targeting a wp-mem/checklist block.' ),
		'version'      => wp_mem_mcp_string( 'Optional content version token for stale-change detection.' ),
	),
	array( 'pageId', 'blockRef', 'action', 'format' ),
	'wp_mem_mcp_blocks_exec_format_inline',
	'wp_mem_mcp_blocks_can_edit',
	array(
		'pageId'       => wp_mem_mcp_id(),
		'version'      => wp_mem_mcp_string(),
		'action'       => wp_mem_mcp_string(),
		'format'       => wp_mem_mcp_string(),
		'resolvedUrl'  => wp_mem_mcp_string(),
		'targetPageId' => array( 'type' => 'integer', 'minimum' => 0 ),
		'block'        => wp_mem_mcp_blocks_summary_schema(),
	)
);

wp_mem_mcp_register(
	'move-blocks',
	array( 9, 11, 12 ),
	'Move a block or selection to a new order',
	'Reorder a single block, contiguous range, or ordered list of blocks to a validated destination while preserving nested block trees, manual anchors, and original block identities. Rejects invalid selections or stale versions before saving.',
	'write',
	array_merge(
		array(
			'pageId'         => wp_mem_mcp_id( 'Editable document ID.' ),
			'version'        => wp_mem_mcp_string( 'Optional content version token to prevent moving stale positions.' ),
			'toIndex'        => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Zero-based destination index in the resulting document.' ),
			'beforeBlockRef' => wp_mem_mcp_string( 'Place moved blocks immediately before this block identifier.' ),
			'afterBlockRef'  => wp_mem_mcp_string( 'Place moved blocks immediately after this block identifier.' ),
			'direction'      => wp_mem_mcp_string( 'Relative move direction.', array( 'up', 'down' ) ),
			'steps'          => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Number of positions to shift when using direction (defaults to 1).' ),
		),
		wp_mem_mcp_blocks_selection_input_properties()
	),
	array( 'pageId' ),
	'wp_mem_mcp_blocks_exec_move_blocks',
	'wp_mem_mcp_blocks_can_edit',
	array(
		'pageId'     => wp_mem_mcp_id(),
		'version'    => wp_mem_mcp_string(),
		'movedCount' => array( 'type' => 'integer', 'minimum' => 1 ),
		'insertedAt' => array( 'type' => 'integer', 'minimum' => 0 ),
		'blocks'     => wp_mem_mcp_list( wp_mem_mcp_blocks_summary_schema() ),
	)
);

wp_mem_mcp_register(
	'duplicate-blocks',
	array( 9, 12 ),
	'Duplicate or copy blocks with fresh identities',
	'Duplicate a single block, contiguous range, or ordered selection of blocks immediately after the selection or at a chosen destination position. Preserves nested content and assigns fresh unique block IDs and deep links to every duplicate.',
	'write',
	array_merge(
		array(
			'pageId'         => wp_mem_mcp_id( 'Editable document ID.' ),
			'version'        => wp_mem_mcp_string( 'Optional content version token for stale-change detection.' ),
			'position'       => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Optional 0-based insertion index for the copied blocks.' ),
			'beforeBlockRef' => wp_mem_mcp_string( 'Optional block identifier to insert the copy before.' ),
			'afterBlockRef'  => wp_mem_mcp_string( 'Optional block identifier to insert the copy after.' ),
		),
		wp_mem_mcp_blocks_selection_input_properties()
	),
	array( 'pageId' ),
	'wp_mem_mcp_blocks_exec_duplicate_blocks',
	'wp_mem_mcp_blocks_can_edit',
	array(
		'pageId'           => wp_mem_mcp_id(),
		'version'          => wp_mem_mcp_string(),
		'insertedAt'       => array( 'type' => 'integer', 'minimum' => 0 ),
		'duplicatedCount'  => array( 'type' => 'integer', 'minimum' => 1 ),
		'blockCount'       => array( 'type' => 'integer', 'minimum' => 0 ),
		'duplicatedBlocks' => wp_mem_mcp_list( wp_mem_mcp_blocks_summary_schema() ),
	)
);

wp_mem_mcp_register(
	'delete-blocks',
	array( 9, 12 ),
	'Delete one or more blocks from a document',
	'Remove a validated single block, contiguous range, or ordered list of blocks from an editable document. Validates the entire selection and optional version before saving so an invalid endpoint never produces a partial delete.',
	'destructive',
	array_merge(
		array(
			'pageId'  => wp_mem_mcp_id( 'Editable document ID.' ),
			'version' => wp_mem_mcp_string( 'Optional content version token for stale-change detection.' ),
		),
		wp_mem_mcp_blocks_selection_input_properties()
	),
	array( 'pageId' ),
	'wp_mem_mcp_blocks_exec_delete_blocks',
	'wp_mem_mcp_blocks_can_edit',
	array(
		'pageId'           => wp_mem_mcp_id(),
		'version'          => wp_mem_mcp_string(),
		'deletedCount'     => array( 'type' => 'integer', 'minimum' => 1 ),
		'deletedBlockRefs' => wp_mem_mcp_list( wp_mem_mcp_string() ),
		'blockCount'       => array( 'type' => 'integer', 'minimum' => 0 ),
		'blocks'           => wp_mem_mcp_list( wp_mem_mcp_blocks_summary_schema() ),
	)
);

wp_mem_mcp_register(
	'transform-block',
	array( 10 ),
	'Convert a block to a compatible workspace type',
	'Transform a single block into a compatible type (paragraph <-> heading, list <-> checklist preserving nesting and ordered state, quote <-> callout preserving nested paragraphs and citations, and related text conversions) while retaining safe inline links, emphasis, text, and applicable stable IDs. Rejects incompatible or lossy conversions (such as separator or callouts with non-paragraph children to paragraph) without saving.',
	'write',
	array(
		'pageId'     => wp_mem_mcp_id( 'Editable document ID.' ),
		'blockRef'   => wp_mem_mcp_string( 'Identifier of the block to convert.' ),
		'targetType' => wp_mem_mcp_string( 'Compatible target workspace block type.', array( 'paragraph', 'heading', 'list', 'checklist', 'quote', 'callout' ) ),
		'level'      => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 6, 'description' => 'Optional heading level when converting to heading (defaults to 2).' ),
		'ordered'    => array( 'type' => 'boolean', 'description' => 'Optional ordered flag when converting to list.' ),
		'tone'       => wp_mem_mcp_string( 'Optional callout tone when converting to callout.', array( 'info', 'warning', 'success', 'danger', 'neutral' ) ),
		'icon'       => wp_mem_mcp_string( 'Optional callout icon when converting to callout.', array( 'info', 'alert', 'check', 'note' ) ),
		'version'    => wp_mem_mcp_string( 'Optional content version token for stale-change detection.' ),
	),
	array( 'pageId', 'blockRef', 'targetType' ),
	'wp_mem_mcp_blocks_exec_transform_block',
	'wp_mem_mcp_blocks_can_edit',
	array(
		'pageId'        => wp_mem_mcp_id(),
		'version'       => wp_mem_mcp_string(),
		'fromBlockName' => wp_mem_mcp_string(),
		'toBlockName'   => wp_mem_mcp_string(),
		'block'         => wp_mem_mcp_blocks_summary_schema(),
	)
);

wp_mem_mcp_register(
	'edit-table-block',
	array( 14 ),
	'Create or edit a structured table block',
	'Create a Gutenberg Table block with optional header and footer sections, or insert/delete rows, insert/delete columns, update cells, or replace sections on an existing table. Escapes all cell values and validates rectangular grid alignment across all sections before saving.',
	'write',
	array(
		'pageId'      => wp_mem_mcp_id( 'Editable document ID.' ),
		'operation'   => wp_mem_mcp_string( 'Table action to perform.', array( 'create', 'replace', 'insert-row', 'delete-row', 'insert-column', 'delete-column', 'update-cell' ) ),
		'blockRef'    => wp_mem_mcp_string( 'Target core/table block identifier (required for all operations except create).' ),
		'position'    => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Optional 0-based insertion position when operation is create.' ),
		'anchor'      => wp_mem_mcp_string( 'Optional manual HTML anchor when operation is create.' ),
		'head'        => wp_mem_mcp_list( wp_mem_mcp_list( wp_mem_mcp_string() ) ),
		'body'        => wp_mem_mcp_list( wp_mem_mcp_list( wp_mem_mcp_string() ) ),
		'foot'        => wp_mem_mcp_list( wp_mem_mcp_list( wp_mem_mcp_string() ) ),
		'caption'     => wp_mem_mcp_string( 'Optional table caption.' ),
		'section'     => wp_mem_mcp_string( 'Target table section for row or cell edits.', array( 'head', 'body', 'foot' ) ),
		'rowIndex'    => array( 'type' => 'integer', 'minimum' => 0, 'description' => '0-based row index within the section.' ),
		'columnIndex' => array( 'type' => 'integer', 'minimum' => 0, 'description' => '0-based column index across all sections.' ),
		'cells'       => wp_mem_mcp_list( wp_mem_mcp_string( 'Cell strings for insert-row; length must match column count.' ) ),
		'headCells'   => wp_mem_mcp_list( wp_mem_mcp_string( 'Header cell values for insert-column.' ) ),
		'bodyCells'   => wp_mem_mcp_list( wp_mem_mcp_string( 'Body cell values for insert-column.' ) ),
		'footCells'   => wp_mem_mcp_list( wp_mem_mcp_string( 'Footer cell values for insert-column.' ) ),
		'value'       => wp_mem_mcp_string( 'New cell value for update-cell.' ),
		'version'     => wp_mem_mcp_string( 'Optional content version token for stale-change detection.' ),
	),
	array( 'pageId', 'operation' ),
	'wp_mem_mcp_blocks_exec_edit_table',
	'wp_mem_mcp_blocks_can_edit',
	array(
		'pageId'   => wp_mem_mcp_id(),
		'version'  => wp_mem_mcp_string(),
		'blockRef' => wp_mem_mcp_string(),
		'table'    => wp_mem_mcp_object(
			array(
				'head'        => wp_mem_mcp_list( wp_mem_mcp_list( wp_mem_mcp_string() ) ),
				'body'        => wp_mem_mcp_list( wp_mem_mcp_list( wp_mem_mcp_string() ) ),
				'foot'        => wp_mem_mcp_list( wp_mem_mcp_list( wp_mem_mcp_string() ) ),
				'caption'     => wp_mem_mcp_string(),
				'rowCount'    => array( 'type' => 'integer', 'minimum' => 0 ),
				'columnCount' => array( 'type' => 'integer', 'minimum' => 0 ),
			)
		),
		'block'    => wp_mem_mcp_blocks_summary_schema(),
	)
);

wp_mem_mcp_register(
	'search-link-targets',
	array( 24, 25 ),
	'Search readable workspace pages for linking',
	'Look up readable, non-trashed workspace pages by title for internal text links and standalone page references. Excludes trashed, private, draft, or password-locked pages the caller cannot read.',
	'read',
	array(
		'query'         => wp_mem_mcp_string( 'Optional title search term.' ),
		'limit'         => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'description' => 'Maximum number of matching pages (defaults to 20).' ),
		'excludePageId' => wp_mem_mcp_id( 'Optional page ID to exclude (for example the current page).' ),
	),
	array(),
	'wp_mem_mcp_blocks_exec_search_link_targets',
	null,
	array(
		'query' => wp_mem_mcp_string(),
		'count' => array( 'type' => 'integer', 'minimum' => 0 ),
		'pages' => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'id'     => wp_mem_mcp_id(),
					'title'  => wp_mem_mcp_string(),
					'url'    => wp_mem_mcp_string(),
					'status' => wp_mem_mcp_string(),
				)
			)
		),
	)
);

wp_mem_mcp_register(
	'insert-page-reference',
	array( 25 ),
	'Insert a standalone page reference block',
	'Insert a native Gutenberg standalone page reference (navigation Page Link or linked Button) pointing to a validated readable workspace page at an optional position. Preserves document order and denies references to trashed or unreadable pages.',
	'write',
	array(
		'pageId'       => wp_mem_mcp_id( 'Editable document ID.' ),
		'targetPageId' => wp_mem_mcp_id( 'Readable workspace page ID to reference.' ),
		'kind'         => wp_mem_mcp_string( 'Standalone block presentation.', array( 'page-link', 'button' ) ),
		'label'        => wp_mem_mcp_string( 'Optional label visible to every reader. Defaults to the public title or “Restricted page”.' ),
		'position'     => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Optional 0-based insertion index; appends when omitted.' ),
		'version'      => wp_mem_mcp_string( 'Optional content version token for stale-change detection.' ),
	),
	array( 'pageId', 'targetPageId' ),
	'wp_mem_mcp_blocks_exec_insert_page_reference',
	'wp_mem_mcp_blocks_can_edit',
	array(
		'pageId'       => wp_mem_mcp_id(),
		'version'      => wp_mem_mcp_string(),
		'insertedAt'   => array( 'type' => 'integer', 'minimum' => 0 ),
		'kind'         => wp_mem_mcp_string(),
		'targetPageId' => wp_mem_mcp_id(),
		'label'        => wp_mem_mcp_string(),
		'url'          => wp_mem_mcp_string(),
		'blockCount'   => array( 'type' => 'integer', 'minimum' => 0 ),
		'block'        => wp_mem_mcp_blocks_summary_schema(),
	)
);
