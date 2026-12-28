<?php
/**
 * Feature #5: Interactive checklist and callout blocks for the WordPress block editor
 * and reading view.
 *
 * Loaded during plugins_loaded by the wp-mem plugin bootstrap.
 * Expects WP_MEM_DIR and WP_MEM_URL constants with trailing slashes.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Return the map of supported callout tones to their labels and default icons.
 *
 * @return array<string, array{label: string, icon: string}>
 */
function wp_mem_feature_5_callout_tones() {
	return array(
		'info'    => array(
			'label' => __( 'Info callout', 'wp-mem' ),
			'icon'  => 'info',
		),
		'warning' => array(
			'label' => __( 'Warning callout', 'wp-mem' ),
			'icon'  => 'alert',
		),
		'success' => array(
			'label' => __( 'Success callout', 'wp-mem' ),
			'icon'  => 'check',
		),
		'danger'  => array(
			'label' => __( 'Danger callout', 'wp-mem' ),
			'icon'  => 'alert',
		),
		'neutral' => array(
			'label' => __( 'Note callout', 'wp-mem' ),
			'icon'  => 'note',
		),
	);
}

/**
 * Allowed inline HTML elements for checklist item rich text.
 *
 * @return array<string, array<string, bool>>
 */
function wp_mem_feature_5_allowed_inline_html() {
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
		'cite'   => array(),
		'br'     => array(),
	);
}

/**
 * Return an accessible decorative inline SVG matching WordPress @wordpress/icons
 * for a known callout icon key (#5).
 *
 * @param string $icon Icon identifier.
 * @return string Safe SVG markup.
 */
function wp_mem_feature_5_callout_svg( $icon ) {
	switch ( $icon ) {
		case 'alert':
			return '<svg class="wp-mem-callout__svg" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 8L12 13M12 14.5L12 16M4.75 12C4.75 7.99593 7.99594 4.75 12 4.75C16.0041 4.75 19.25 7.99594 19.25 12C19.25 16.0041 16.0041 19.25 12 19.25C7.99594 19.25 4.75 16.0041 4.75 12Z"></path></svg>';
		case 'check':
			return '<svg class="wp-mem-callout__svg" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true" focusable="false"><path d="M7 12L10 15L17 8"></path></svg>';
		case 'note':
			return '<svg class="wp-mem-callout__svg" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true" focusable="false"><path d="M8.5 8.25H15.5M8.5 11.75H15.5M8.5 15.25H15.5M18.25 18V6C18.25 5.30964 17.6904 4.75 17 4.75H7C6.30964 4.75 5.75 5.30964 5.75 6L5.75 18C5.75 18.6904 6.30964 19.25 7 19.25H17C17.6904 19.25 18.25 18.6904 18.25 18Z"></path></svg>';
		case 'info':
		default:
			return '<svg class="wp-mem-callout__svg" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 16V11M12 9.5V8M19.25 12C19.25 16.0041 16.0041 19.25 12 19.25C7.99594 19.25 4.75 16.0041 4.75 12C4.75 7.99594 7.99594 4.75 12 4.75C16.0041 4.75 19.25 7.99594 19.25 12Z"></path></svg>';
	}
}

/**
 * Compute asset version based on file modification time.
 *
 * @param string $relative_path Path relative to WP_MEM_DIR.
 * @return string
 */
function wp_mem_feature_5_asset_version( $relative_path ) {
	$full_path = WP_MEM_DIR . $relative_path;
	if ( file_exists( $full_path ) ) {
		return (string) filemtime( $full_path );
	}
	return wp_mem_version();
}

/**
 * Register shared assets and the checklist and callout blocks.
 */
function wp_mem_feature_5_register_blocks() {
	if ( ! defined( 'WP_MEM_DIR' ) || ! defined( 'WP_MEM_URL' ) ) {
		return;
	}

	wp_register_style(
		'wp-mem-feature-5-style',
		WP_MEM_URL . 'assets/features/5.css',
		array(),
		wp_mem_feature_5_asset_version( 'assets/features/5.css' )
	);

	$editor_deps = array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n', 'wp-rich-text', 'wp-data', 'wp-dom' );
	if ( function_exists( 'wp_mem_register_shared_helpers_script' ) && '' !== wp_mem_register_shared_helpers_script() ) {
		$editor_deps[] = 'wp-mem-helpers';
	}

	wp_register_script(
		'wp-mem-feature-5-editor',
		WP_MEM_URL . 'assets/features/5.js',
		$editor_deps,
		wp_mem_feature_5_asset_version( 'assets/features/5.js' ),
		true
	);

	wp_register_script(
		'wp-mem-feature-5-view',
		WP_MEM_URL . 'assets/features/5.js',
		array(),
		wp_mem_feature_5_asset_version( 'assets/features/5.js' ),
		true
	);

	register_block_type(
		'wp-mem/checklist',
		array(
			'api_version'     => 3,
			'title'           => __( 'Checklist', 'wp-mem' ),
			'description'     => __( 'Track action items with accessible interactive checkboxes that persist across reloads.', 'wp-mem' ),
			'category'        => 'text',
			'icon'            => 'yes-alt',
			'keywords'        => array( 'checklist', 'tasks', 'todo', 'checkbox' ),
			'attributes'      => array(
				'items'   => array(
					'type'    => 'array',
					'default' => array(
						array(
							'id'      => 't1',
							'text'    => '',
							'checked' => false,
						),
					),
				),
				'ordered' => array(
					'type'    => 'boolean',
					'default' => false,
				),
			),
			'supports'        => array(
				'html'    => false,
				'anchor'  => true,
				'spacing' => array(
					'margin'  => true,
					'padding' => true,
				),
			),
			'editor_script'   => 'wp-mem-feature-5-editor',
			'uses_context'    => array( 'postId' ),
			'style'           => 'wp-mem-feature-5-style',
			'render_callback' => 'wp_mem_feature_5_render_checklist',
		)
	);

	register_block_type(
		'wp-mem/callout',
		array(
			'api_version'     => 3,
			'title'           => __( 'Callout', 'wp-mem' ),
			'description'     => __( 'Highlight key notes, tips, or warnings with consistent styling in editing and reading views.', 'wp-mem' ),
			'category'        => 'design',
			'icon'            => 'info-outline',
			'keywords'        => array( 'callout', 'notice', 'alert', 'warning', 'info' ),
			'attributes'      => array(
				'tone'     => array(
					'type'    => 'string',
					'default' => 'info',
				),
				'icon'     => array(
					'type'    => 'string',
					'default' => 'info',
				),
				'text'     => array(
					'type'    => 'string',
					'default' => '',
				),
				'citation' => array(
					'type'    => 'string',
					'default' => '',
				),
			),
			'supports'        => array(
				'html'    => false,
				'anchor'  => true,
				'color'   => array(
					'background' => true,
					'text'       => true,
				),
				'spacing' => array(
					'margin'  => true,
					'padding' => true,
				),
			),
			'editor_script'   => 'wp-mem-feature-5-editor',
			'style'           => 'wp-mem-feature-5-style',
			'render_callback' => 'wp_mem_feature_5_render_callout',
		)
	);
}
add_action( 'init', 'wp_mem_feature_5_register_blocks' );

/**
 * Render the interactive wp-mem/checklist block on the front end.
 *
 * @param array<string, mixed> $attributes Block attributes.
 * @param string               $content    Saved inner content (unused for dynamic checklist).
 * @param WP_Block             $block      Block instance.
 * @return string
 */
function wp_mem_feature_5_render_checklist( $attributes, $content = '', $block = null ) {
	static $post_block_counters = array();
	static $script_localized    = false;

	$items = isset( $attributes['items'] ) && is_array( $attributes['items'] )
		? $attributes['items']
		: array();

	$post_id = 0;
	if ( is_object( $block ) && isset( $block->context['postId'] ) ) {
		$post_id = (int) $block->context['postId'];
	} elseif ( function_exists( 'get_the_ID' ) ) {
		$post_id = (int) get_the_ID();
	}

	if ( ! isset( $post_block_counters[ $post_id ] ) ) {
		$post_block_counters[ $post_id ] = 0;
	}
	$block_index = $post_block_counters[ $post_id ];
	$post_block_counters[ $post_id ]++;

	$can_edit = $post_id > 0 && is_user_logged_in() && (
		function_exists( 'wp_mem_sharing_can' )
			? wp_mem_sharing_can( $post_id, 'edit' )
			: current_user_can( 'edit_post', $post_id )
	);

	if ( $can_edit && ! $script_localized ) {
		$script_localized = true;
		wp_enqueue_script( 'wp-mem-feature-5-view' );
		wp_add_inline_script(
			'wp-mem-feature-5-view',
			'window.wpMemFeature5 = ' . wp_json_encode(
				array(
					'restUrl' => esc_url_raw( rest_url( 'wp-mem/v1/checklist/toggle' ) ),
					'nonce'   => wp_create_nonce( 'wp_rest' ),
					'i18n'    => array(
						'checked'   => __( 'Marked task as complete.', 'wp-mem' ),
						'unchecked' => __( 'Marked task as incomplete.', 'wp-mem' ),
						'saveError' => __( 'Could not save task state. Change reverted.', 'wp-mem' ),
					),
				)
			) . ';',
			'before'
		);
	}

	$wrapper_attributes = get_block_wrapper_attributes(
		array(
			'class'                 => 'wp-mem-checklist',
			'data-wp-mem-checklist' => 'true',
			'data-post-id'          => (string) $post_id,
			'data-block-index'      => (string) $block_index,
			'data-editable'         => $can_edit ? 'true' : 'false',
		)
	);

	$allowed_html = wp_mem_feature_5_allowed_inline_html();
	$normalized   = array();
	$prev_depth   = 0;

	foreach ( $items as $index => $item ) {
		if ( ! is_array( $item ) ) {
			continue;
		}
		$item_id = isset( $item['id'] ) && '' !== (string) $item['id']
			? (string) $item['id']
			: 'item-' . ( $index + 1 );
		$raw_depth = isset( $item['depth'] ) ? (int) $item['depth'] : 0;
		$depth     = max( 0, min( 5, $raw_depth ) );
		if ( empty( $normalized ) ) {
			$depth = 0;
		} elseif ( $depth > $prev_depth + 1 ) {
			$depth = $prev_depth + 1;
		}
		$prev_depth = $depth;

		$normalized[] = array(
			'id'       => $item_id,
			'checked'  => ! empty( $item['checked'] ),
			'text'     => wp_kses( isset( $item['text'] ) ? (string) $item['text'] : '', $allowed_html ),
			'depth'    => $depth,
			'children' => array(),
		);
	}

	// Build a nested hierarchy tree from depth annotations (#10).
	$tree  = array();
	$stack = array();
	foreach ( $normalized as $node ) {
		$d = $node['depth'];
		while ( count( $stack ) > $d ) {
			array_pop( $stack );
		}
		if ( empty( $stack ) ) {
			$tree[]  = $node;
			$stack[] = &$tree[ count( $tree ) - 1 ];
		} else {
			$parent               = &$stack[ count( $stack ) - 1 ];
			$parent['children'][] = $node;
			$child_idx            = count( $parent['children'] ) - 1;
			$stack[]              = &$parent['children'][ $child_idx ];
			unset( $parent );
		}
	}
	unset( $stack );

	$render_nodes = null;
	$render_nodes = static function ( array $nodes ) use ( &$render_nodes, $can_edit ): string {
		$markup = '';
		foreach ( $nodes as $node ) {
			$input_id   = wp_unique_id( 'wp-mem-checklist-cb-' );
			$label_id   = wp_unique_id( 'wp-mem-checklist-text-' );
			$item_class = 'wp-mem-checklist__item' . ( $node['checked'] ? ' is-checked' : '' );
			$disabled   = $can_edit ? '' : ' disabled="disabled" aria-disabled="true"';
			$children   = ! empty( $node['children'] )
				? '<ul class="wp-mem-checklist__list wp-mem-checklist__sublist" role="list">' . $render_nodes( $node['children'] ) . '</ul>'
				: '';

			$markup .= sprintf(
				'<li class="%1$s" data-item-id="%2$s" data-depth="%3$d">'
				. '<div class="wp-mem-checklist__row">'
				. '<input type="checkbox" id="%4$s" class="wp-mem-checklist__checkbox" aria-labelledby="%5$s"%6$s%7$s />'
				. '<span id="%5$s" class="wp-mem-checklist__text">%8$s</span>'
				. '</div>'
				. '%9$s'
				. '</li>',
				esc_attr( $item_class ),
				esc_attr( $node['id'] ),
				(int) $node['depth'],
				esc_attr( $input_id ),
				esc_attr( $label_id ),
				checked( $node['checked'], true, false ),
				$disabled,
				$node['text'],
				$children
			);
		}
		return $markup;
	};

	$list_markup = $render_nodes( $tree );
	if ( false !== stripos( $list_markup, '<a' ) ) {
		$links = new WP_HTML_Tag_Processor( $list_markup );
		while ( $links->next_tag( 'A' ) ) {
			wp_mem_secure_inline_link_rel( $links );
		}
		$list_markup = $links->get_updated_html();
	}

	return sprintf(
		'<div %1$s><ul class="wp-mem-checklist__list" role="list">%2$s</ul><p class="wp-mem-sr-only" aria-live="polite" data-wp-mem-status></p></div>',
		$wrapper_attributes,
		$list_markup
	);
}

/**
 * Render the wp-mem/callout block on the front end.
 *
 * Supports nested InnerBlocks content as well as legacy single-paragraph and
 * text-attribute callouts, plus optional quote attribution (#5, #10).
 *
 * @param array<string, mixed> $attributes Block attributes.
 * @param string               $content    Saved or rendered inner HTML.
 * @param WP_Block|null        $block      Block instance.
 * @return string
 */
function wp_mem_feature_5_render_callout( $attributes, $content = '', $block = null ) {
	$tones = wp_mem_feature_5_callout_tones();
	$tone  = isset( $attributes['tone'] ) && is_string( $attributes['tone'] ) && isset( $tones[ $attributes['tone'] ] )
		? $attributes['tone']
		: 'info';

	$allowed_icons = array( 'info', 'alert', 'check', 'note' );
	$icon          = isset( $attributes['icon'] ) && is_string( $attributes['icon'] ) && in_array( $attributes['icon'], $allowed_icons, true )
		? $attributes['icon']
		: $tones[ $tone ]['icon'];

	$has_inner_blocks = is_object( $block ) && ! empty( $block->inner_blocks );
	$body             = trim( (string) $content );
	if ( '' === $body && isset( $attributes['text'] ) && '' !== (string) $attributes['text'] ) {
		$body = '<p>' . wp_kses( (string) $attributes['text'], wp_mem_feature_5_allowed_inline_html() ) . '</p>';
	} elseif ( ! $has_inner_blocks ) {
		$body = wp_kses_post( $body );
	}

	if ( isset( $attributes['citation'] ) && is_string( $attributes['citation'] ) && '' !== trim( $attributes['citation'] ) ) {
		$safe_citation = wp_kses( $attributes['citation'], wp_mem_feature_5_allowed_inline_html() );
		if ( '' !== trim( $safe_citation ) ) {
			$body .= '<cite class="wp-mem-callout__citation">' . $safe_citation . '</cite>';
		}
	}

	$wrapper_attributes = get_block_wrapper_attributes(
		array(
			'class'      => 'wp-mem-callout wp-mem-callout--' . $tone,
			'role'       => 'note',
			'aria-label' => $tones[ $tone ]['label'],
			'data-tone'  => $tone,
			'data-icon'  => $icon,
		)
	);

	return sprintf(
		'<aside %1$s><span class="wp-mem-callout__icon" aria-hidden="true">%2$s</span><div class="wp-mem-callout__content">%3$s</div></aside>',
		$wrapper_attributes,
		wp_mem_feature_5_callout_svg( $icon ),
		$body
	);
}

/**
 * Recursively locate the Nth wp-mem/checklist block in a parsed block tree and
 * toggle only the requested item's checked state.
 *
 * @param array<int, array<string, mixed>> $blocks        Parsed blocks.
 * @param int                              $target_index  Zero-based checklist block index.
 * @param string                           $item_id       Target checklist item ID.
 * @param bool                             $checked       Desired checked state.
 * @param int                              $current_index Running checklist block counter (by ref).
 * @param bool                             $updated       Whether an item was updated (by ref).
 * @return array<int, array<string, mixed>>
 */
function wp_mem_feature_5_update_checklist_in_tree( $blocks, $target_index, $item_id, $checked, &$current_index, &$updated ) {
	foreach ( $blocks as $idx => $block ) {
		if ( isset( $block['blockName'] ) && 'wp-mem/checklist' === $block['blockName'] ) {
			if ( $current_index === $target_index ) {
				$items = isset( $block['attrs']['items'] ) && is_array( $block['attrs']['items'] )
					? $block['attrs']['items']
					: array();

				foreach ( $items as $item_idx => $item ) {
					if ( ! is_array( $item ) ) {
						continue;
					}
					$candidate_id = isset( $item['id'] ) && '' !== (string) $item['id']
						? (string) $item['id']
						: 'item-' . ( $item_idx + 1 );

					if ( $candidate_id === $item_id ) {
						$items[ $item_idx ]['checked'] = (bool) $checked;
						$updated                       = true;
						break;
					}
				}

				if ( $updated ) {
					$blocks[ $idx ]['attrs']['items'] = $items;
				}
			}
			$current_index++;
		}

		if ( ! $updated && ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			$blocks[ $idx ]['innerBlocks'] = wp_mem_feature_5_update_checklist_in_tree(
				$block['innerBlocks'],
				$target_index,
				$item_id,
				$checked,
				$current_index,
				$updated
			);
		}
	}

	return $blocks;
}

/**
 * REST callback to persist a checklist item toggle from the reading view.
 *
 * @param WP_REST_Request $request REST request instance.
 * @return WP_REST_Response|WP_Error
 */
function wp_mem_feature_5_rest_toggle_checklist( WP_REST_Request $request ) {
	$post_id     = (int) $request->get_param( 'post_id' );
	$block_index = (int) $request->get_param( 'block_index' );
	$item_id     = (string) $request->get_param( 'item_id' );
	$checked     = (bool) $request->get_param( 'checked' );

	$post = get_post( $post_id );
	if ( ! $post ) {
		return new WP_Error(
			'wp_mem_post_not_found',
			__( 'The requested post could not be found.', 'wp-mem' ),
			array( 'status' => 404 )
		);
	}

	$blocks        = parse_blocks( $post->post_content );
	$current_index = 0;
	$updated       = false;
	$next_blocks   = wp_mem_feature_5_update_checklist_in_tree(
		$blocks,
		$block_index,
		$item_id,
		$checked,
		$current_index,
		$updated
	);

	if ( ! $updated ) {
		return new WP_Error(
			'wp_mem_checklist_item_not_found',
			__( 'The checklist item could not be found.', 'wp-mem' ),
			array( 'status' => 404 )
		);
	}

	$serialized = serialize_blocks( $next_blocks );
	$result     = wp_update_post(
		array(
			'ID'           => $post_id,
			'post_content' => wp_slash( $serialized ),
		),
		true
	);

	if ( is_wp_error( $result ) ) {
		return $result;
	}

	return new WP_REST_Response(
		array(
			'ok'          => true,
			'post_id'     => $post_id,
			'block_index' => $block_index,
			'item_id'     => $item_id,
			'checked'     => $checked,
		),
		200
	);
}

/**
 * Register the REST endpoint for persisting front-end checklist toggles.
 */
function wp_mem_feature_5_register_rest_routes() {
	register_rest_route(
		'wp-mem/v1',
		'/checklist/toggle',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'wp_mem_feature_5_rest_toggle_checklist',
			'permission_callback' => function ( WP_REST_Request $request ) {
				$post_id = (int) $request->get_param( 'post_id' );
				return $post_id > 0 && is_user_logged_in() && (
					function_exists( 'wp_mem_sharing_can' )
						? wp_mem_sharing_can( $post_id, 'edit' )
						: current_user_can( 'edit_post', $post_id )
				);
			},
			'args'                => array(
				'post_id'     => array(
					'required'          => true,
					'type'              => 'integer',
					'sanitize_callback' => 'absint',
				),
				'block_index' => array(
					'required'          => true,
					'type'              => 'integer',
					'sanitize_callback' => 'absint',
				),
				'item_id'     => array(
					'required'          => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'checked'     => array(
					'required' => true,
					'type'     => 'boolean',
				),
			),
		)
	);
}
add_action( 'rest_api_init', 'wp_mem_feature_5_register_rest_routes' );

/** The workspace inserts rendered blocks after the initial document loads. */
function wp_mem_feature_5_workspace_assets() {
	if ( ! function_exists( 'wp_mem_is_workspace_request' ) || ! wp_mem_is_workspace_request() ) {
		return;
	}
	wp_enqueue_style( 'wp-mem-feature-5-style' );
	wp_enqueue_script( 'wp-mem-feature-5-view' );
	wp_add_inline_script(
		'wp-mem-feature-5-view',
		'window.wpMemFeature5 = ' . wp_json_encode( array(
			'restUrl' => rest_url( 'wp-mem/v1/checklist/toggle' ),
			'nonce'   => wp_create_nonce( 'wp_rest' ),
		), JSON_HEX_TAG | JSON_HEX_AMP ) . ';',
		'before'
	);
}
add_action( 'wp_enqueue_scripts', 'wp_mem_feature_5_workspace_assets', 20 );
