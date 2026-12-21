<?php
/**
 * Issue #27: Extend block anchors with a stable copy-link action.
 *
 * Assigns persistent identifiers to linkable blocks while preserving manual
 * HTML anchors, regenerates IDs for duplicated blocks, renders matching target
 * anchors in both editor and reading views, and exposes permission-checked
 * deep-link construction and resolution endpoints.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'wp_mem_feature_27_get_linkable_blocks' ) ) {
	/**
	 * Return block types eligible for persistent deep-link anchors.
	 *
	 * @return array<string>
	 */
	function wp_mem_feature_27_get_linkable_blocks() {
		$defaults = array(
			'core/paragraph',
			'core/heading',
			'core/list',
			'core/quote',
			'core/code',
			'core/preformatted',
			'core/pullquote',
			'core/table',
			'core/image',
			'core/group',
			'core/details',
		);

		return (array) apply_filters( 'wp_mem_linkable_blocks', $defaults );
	}
}

if ( ! function_exists( 'wp_mem_feature_27_user_can_view_page' ) ) {
	/**
	 * Verify whether a user has permission to view a page before resolving any block anchor.
	 *
	 * @param WP_Post|int $post    Page object or ID.
	 * @param int|null    $user_id Optional user ID.
	 * @return bool
	 */
	function wp_mem_feature_27_user_can_view_page( $post, $user_id = null ) {
		if ( function_exists( 'wp_mem_feature_26_user_can_view_page' ) ) {
			return wp_mem_feature_26_user_can_view_page( $post, $user_id );
		}

		$page = $post instanceof WP_Post ? $post : get_post( absint( $post ) );
		if ( ! ( $page instanceof WP_Post ) || 'page' !== $page->post_type ) {
			return false;
		}

		if ( in_array( $page->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
			return false;
		}

		$user_id    = null === $user_id ? get_current_user_id() : absint( $user_id );
		$is_author  = $user_id > 0 && (int) $page->post_author === $user_id;
		$visibility = get_post_meta( $page->ID, '_wp_mem_visibility', true );
		$is_private = ( 'private' === $page->post_status ) || ( 'private' === $visibility );

		if ( $is_private ) {
			if ( $user_id <= 0 || ! user_can( $user_id, 'read_post', $page->ID ) ) {
				return false;
			}

			$allowed_users = get_post_meta( $page->ID, '_wp_mem_allowed_user_ids', true );
			if ( is_array( $allowed_users ) && ! empty( $allowed_users ) ) {
				$allowed_ids = array_map( 'absint', $allowed_users );
				if ( ! $is_author && ! in_array( $user_id, $allowed_ids, true ) ) {
					return false;
				}
			} elseif ( ! $is_author && ! user_can( $user_id, 'read_private_pages' ) ) {
				return false;
			}
		}

		if ( 'publish' === $page->post_status ) {
			if ( ! empty( $page->post_password ) ) {
				if ( $user_id > 0 && user_can( $user_id, 'edit_post', $page->ID ) ) {
					return true;
				}
				return ! post_password_required( $page );
			}
			return true;
		}

		if ( 'private' === $page->post_status ) {
			return true;
		}

		return $user_id > 0 && user_can( $user_id, 'edit_post', $page->ID );
	}
}

if ( ! function_exists( 'wp_mem_feature_27_generate_block_id' ) ) {
	/**
	 * Generate a clean, persistent, HTML-safe block ID.
	 *
	 * @return string
	 */
	function wp_mem_feature_27_generate_block_id() {
		try {
			return 'b-' . bin2hex( random_bytes( 5 ) );
		} catch ( Exception $e ) {
			return 'b-' . substr( md5( uniqid( '', true ) ), 0, 10 );
		}
	}
}

if ( ! function_exists( 'wp_mem_feature_27_resolve_block_anchor' ) ) {
	/**
	 * Resolve a block's effective anchor, respecting manual HTML anchors first.
	 *
	 * @param array $attrs Block attributes.
	 * @return string
	 */
	function wp_mem_feature_27_resolve_block_anchor( array $attrs ) {
		if ( ! empty( $attrs['anchor'] ) && is_string( $attrs['anchor'] ) ) {
			$manual = sanitize_html_class( trim( $attrs['anchor'] ) );
			if ( '' !== $manual ) {
				return $manual;
			}
		}

		if ( ! empty( $attrs['wpMemBlockId'] ) && is_string( $attrs['wpMemBlockId'] ) ) {
			$block_id = sanitize_html_class( trim( $attrs['wpMemBlockId'] ) );
			if ( '' !== $block_id ) {
				return 'block-' . $block_id;
			}
		}

		return '';
	}
}

if ( ! function_exists( 'wp_mem_feature_27_assign_unique_block_ids' ) ) {
	/**
	 * Recursively assign persistent unique wpMemBlockId attributes to linkable blocks.
	 *
	 * @param array $blocks          Parsed blocks.
	 * @param array $linkable_blocks List of linkable block names.
	 * @param array $seen_ids        Map of already seen block IDs within the post.
	 * @return array
	 */
	function wp_mem_feature_27_assign_unique_block_ids( array $blocks, array $linkable_blocks, array &$seen_ids ) {
		$updated = array();

		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			$block_name = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
			if ( '' !== $block_name && in_array( $block_name, $linkable_blocks, true ) ) {
				if ( ! isset( $block['attrs'] ) || ! is_array( $block['attrs'] ) ) {
					$block['attrs'] = array();
				}

				$existing_id = isset( $block['attrs']['wpMemBlockId'] ) && is_string( $block['attrs']['wpMemBlockId'] )
					? sanitize_html_class( trim( $block['attrs']['wpMemBlockId'] ) )
					: '';

				if ( '' === $existing_id || isset( $seen_ids[ $existing_id ] ) ) {
					do {
						$existing_id = wp_mem_feature_27_generate_block_id();
					} while ( isset( $seen_ids[ $existing_id ] ) );
				}

				$seen_ids[ $existing_id ]       = true;
				$block['attrs']['wpMemBlockId'] = $existing_id;
			}

			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$block['innerBlocks'] = wp_mem_feature_27_assign_unique_block_ids(
					$block['innerBlocks'],
					$linkable_blocks,
					$seen_ids
				);
			}

			$updated[] = $block;
		}

		return $updated;
	}
}

if ( ! function_exists( 'wp_mem_feature_27_ensure_block_ids_on_save' ) ) {
	/**
	 * Ensure every linkable block on a page receives a stable unique ID on save.
	 *
	 * @param array $data    Slashed post data.
	 * @param array $postarr Raw post data.
	 * @return array
	 */
	function wp_mem_feature_27_ensure_block_ids_on_save( $data, $postarr ) {
		if ( ! is_array( $data ) || empty( $data['post_type'] ) || 'page' !== $data['post_type'] ) {
			return $data;
		}

		if ( empty( $data['post_content'] ) || ! function_exists( 'parse_blocks' ) || ! function_exists( 'serialize_blocks' ) ) {
			return $data;
		}

		$raw_content = wp_unslash( $data['post_content'] );
		if ( ! is_string( $raw_content ) || ! has_blocks( $raw_content ) ) {
			return $data;
		}

		$parsed = parse_blocks( $raw_content );
		if ( empty( $parsed ) ) {
			return $data;
		}

		$seen_ids        = array();
		$linkable_blocks = wp_mem_feature_27_get_linkable_blocks();
		$updated_blocks  = wp_mem_feature_27_assign_unique_block_ids( $parsed, $linkable_blocks, $seen_ids );

		$data['post_content'] = wp_slash( serialize_blocks( $updated_blocks ) );
		return $data;
	}
}

if ( ! function_exists( 'wp_mem_feature_27_inject_block_anchor' ) ) {
	/**
	 * Inject the stable anchor ID onto rendered linkable blocks when no manual id exists.
	 *
	 * @param string $block_content Rendered block HTML.
	 * @param array  $block         Parsed block data.
	 * @return string
	 */
	function wp_mem_feature_27_inject_block_anchor( $block_content, $block ) {
		if ( ! is_string( $block_content ) || '' === trim( $block_content ) || ! is_array( $block ) ) {
			return $block_content;
		}

		$block_name = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
		if ( '' === $block_name || ! in_array( $block_name, wp_mem_feature_27_get_linkable_blocks(), true ) ) {
			return $block_content;
		}

		$attrs  = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
		$anchor = wp_mem_feature_27_resolve_block_anchor( $attrs );
		if ( '' === $anchor ) {
			return $block_content;
		}

		// Public links use the regular HTML id. Only the workspace needs the block metadata.
		$block_id = is_user_logged_in() && isset( $attrs['wpMemBlockId'] ) && is_string( $attrs['wpMemBlockId'] )
			? sanitize_html_class( trim( $attrs['wpMemBlockId'] ) )
			: '';

		if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
			$processor = new WP_HTML_Tag_Processor( $block_content );
			if ( $processor->next_tag() ) {
				$existing_id = $processor->get_attribute( 'id' );
				if ( null === $existing_id || '' === $existing_id ) {
					$processor->set_attribute( 'id', $anchor );
				}
				if ( '' !== $block_id ) {
					$processor->set_attribute( 'data-wp-mem-block-id', $block_id );
				}
				return $processor->get_updated_html();
			}
		}

		if ( preg_match( '/^(\s*<[a-zA-Z][a-zA-Z0-9:-]*\b)([^>]*)(>)/', $block_content, $matches ) ) {
			$has_id = (bool) preg_match( '/\bid\s*=/i', $matches[2] );
			$extra  = '';
			if ( ! $has_id ) {
				$extra .= ' id="' . esc_attr( $anchor ) . '"';
			}
			if ( '' !== $block_id && ! preg_match( '/\bdata-wp-mem-block-id\s*=/i', $matches[2] ) ) {
				$extra .= ' data-wp-mem-block-id="' . esc_attr( $block_id ) . '"';
			}
			if ( '' !== $extra ) {
				return preg_replace(
					'/^(\s*<[a-zA-Z][a-zA-Z0-9:-]*\b)([^>]*)(>)/',
					'$1$2' . $extra . '$3',
					$block_content,
					1
				);
			}
		}

		return $block_content;
	}
}

if ( ! function_exists( 'wp_mem_feature_27_flatten_blocks' ) ) {
	/**
	 * Flatten parsed blocks in document order for deep-link lookup.
	 *
	 * @param array $blocks Parsed blocks.
	 * @param array $output Accumulator array.
	 * @return void
	 */
	function wp_mem_feature_27_flatten_blocks( array $blocks, array &$output ) {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) || empty( $block['blockName'] ) ) {
				continue;
			}
			$output[] = $block;
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				wp_mem_feature_27_flatten_blocks( $block['innerBlocks'], $output );
			}
		}
	}
}

if ( ! function_exists( 'wp_mem_feature_27_register_rest_routes' ) ) {
	/**
	 * Register REST endpoints for building and resolving permission-checked block deep links.
	 *
	 * @return void
	 */
	function wp_mem_feature_27_register_rest_routes() {
		register_rest_route(
			'wp-mem/v1',
			'/pages/(?P<id>\d+)/block-link',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'wp_mem_feature_27_rest_build_block_link',
				'permission_callback' => 'wp_mem_feature_27_rest_page_permission',
				'args'                => array(
					'id'       => array(
						'required'          => true,
						'validate_callback' => static function ( $param ) {
							return is_numeric( $param ) && (int) $param > 0;
						},
						'sanitize_callback' => 'absint',
					),
					'block_id' => array(
						'required'          => true,
						'sanitize_callback' => 'sanitize_html_class',
					),
				),
			)
		);

		register_rest_route(
			'wp-mem/v1',
			'/resolve-block-link',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'wp_mem_feature_27_rest_resolve_block_link',
				'permission_callback' => 'wp_mem_feature_27_rest_resolve_permission',
				'args'                => array(
					'href' => array(
						'required'          => true,
						'sanitize_callback' => 'esc_url_raw',
					),
				),
			)
		);
	}
}

if ( ! function_exists( 'wp_mem_feature_27_find_page_id_from_href' ) ) {
	/**
	 * Resolve a deep-link href's URL path to a WordPress page ID.
	 *
	 * @param string $href Deep link URL or relative path with optional fragment.
	 * @return int Page ID or 0 if not found.
	 */
	function wp_mem_feature_27_find_page_id_from_href( $href ) {
		$url = strtok( (string) $href, '#' );
		if ( ! is_string( $url ) || '' === $url ) {
			return 0;
		}

		$page_id = url_to_postid( $url );
		if ( $page_id <= 0 ) {
			$path = wp_parse_url( $url, PHP_URL_PATH );
			if ( is_string( $path ) ) {
				$trimmed_path = trim( $path, '/' );
				$page         = get_page_by_path( $trimmed_path, OBJECT, 'page' );
				if ( $page instanceof WP_Post ) {
					$page_id = (int) $page->ID;
				} elseif ( function_exists( 'wp_mem_feature_22_resolve_old_path' ) ) {
					$rel_path = function_exists( 'wp_mem_feature_22_extract_request_path' )
						? wp_mem_feature_22_extract_request_path( $url )
						: $trimmed_path;
					$resolved = wp_mem_feature_22_resolve_old_path( $rel_path );
					if ( 'unique' === $resolved['status'] && $resolved['page_id'] > 0 ) {
						$page_id = (int) $resolved['page_id'];
					}
				}
			}
		}

		if ( $page_id > 0 && 'page' === get_post_type( $page_id ) ) {
			return (int) $page_id;
		}

		return 0;
	}
}

if ( ! function_exists( 'wp_mem_feature_27_rest_resolve_permission' ) ) {
	/**
	 * Permission callback for GET /wp-mem/v1/resolve-block-link.
	 * Enforces page visibility and object capability checks before block lookup.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return true|WP_Error
	 */
	function wp_mem_feature_27_rest_resolve_permission( WP_REST_Request $request ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'wp_mem_forbidden', __( 'Sign in to resolve workspace links.', 'wp-mem' ), array( 'status' => 403 ) );
		}

		$page_id = wp_mem_feature_27_find_page_id_from_href( (string) $request['href'] );
		if ( $page_id <= 0 ) {
			return true;
		}

		if ( ! wp_mem_feature_27_user_can_view_page( $page_id, get_current_user_id() ) ) {
			return new WP_Error(
				'wp_mem_forbidden',
				__( 'You are not allowed to access this page.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}
}

if ( ! function_exists( 'wp_mem_feature_27_rest_page_permission' ) ) {
	/**
	 * Permission callback for GET /wp-mem/v1/pages/{id}/block-link.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return true|WP_Error
	 */
	function wp_mem_feature_27_rest_page_permission( WP_REST_Request $request ) {
		$page_id = absint( $request['id'] );
		if ( ! is_user_logged_in() || ! wp_mem_feature_27_user_can_view_page( $page_id, get_current_user_id() ) ) {
			return new WP_Error(
				'wp_mem_forbidden',
				__( 'You are not allowed to access this page.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}
}

if ( ! function_exists( 'wp_mem_feature_27_rest_build_block_link' ) ) {
	/**
	 * Build a stable deep link for a specific block on a page.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	function wp_mem_feature_27_rest_build_block_link( WP_REST_Request $request ) {
		$page     = get_post( absint( $request['id'] ) );
		$block_id = sanitize_html_class( (string) $request['block_id'] );

		if ( ! ( $page instanceof WP_Post ) || '' === $block_id ) {
			return new WP_Error( 'wp_mem_block_not_found', __( 'Block not found.', 'wp-mem' ), array( 'status' => 404 ) );
		}

		$blocks = array();
		if ( function_exists( 'parse_blocks' ) ) {
			wp_mem_feature_27_flatten_blocks( parse_blocks( $page->post_content ), $blocks );
		}

		foreach ( $blocks as $block ) {
			$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
			if ( isset( $attrs['wpMemBlockId'] ) && sanitize_html_class( (string) $attrs['wpMemBlockId'] ) === $block_id ) {
				$anchor = wp_mem_feature_27_resolve_block_anchor( $attrs );
				$href   = get_permalink( $page ) . '#' . $anchor;

				return rest_ensure_response(
					array(
						'pageId'  => (int) $page->ID,
						'blockId' => $block_id,
						'anchor'  => $anchor,
						'href'    => $href,
					)
				);
			}
		}

		return new WP_Error( 'wp_mem_block_not_found', __( 'Block not found.', 'wp-mem' ), array( 'status' => 404 ) );
	}
}

if ( ! function_exists( 'wp_mem_feature_27_rest_resolve_block_link' ) ) {
	/**
	 * Resolve a deep-link URL to a block AFTER enforcing page permissions.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	function wp_mem_feature_27_rest_resolve_block_link( WP_REST_Request $request ) {
		$href    = (string) $request['href'];
		$hash    = wp_parse_url( $href, PHP_URL_FRAGMENT );
		$page_id = wp_mem_feature_27_find_page_id_from_href( $href );

		if ( $page_id <= 0 ) {
			return new WP_Error( 'wp_mem_not_found', __( 'Page not found.', 'wp-mem' ), array( 'status' => 404 ) );
		}

		// Defense-in-depth access check before inspecting or locating blocks.
		if ( ! wp_mem_feature_27_user_can_view_page( $page_id, get_current_user_id() ) ) {
			return new WP_Error(
				'wp_mem_forbidden',
				__( 'You are not allowed to access this page.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}

		$fragment = is_string( $hash ) ? sanitize_html_class( rawurldecode( $hash ) ) : '';
		if ( '' === $fragment ) {
			return new WP_Error( 'wp_mem_block_not_found', __( 'Block not found.', 'wp-mem' ), array( 'status' => 404 ) );
		}

		$page   = get_post( $page_id );
		$blocks = array();
		if ( $page instanceof WP_Post && function_exists( 'parse_blocks' ) ) {
			wp_mem_feature_27_flatten_blocks( parse_blocks( $page->post_content ), $blocks );
		}

		foreach ( $blocks as $index => $block ) {
			$attrs  = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
			$anchor = wp_mem_feature_27_resolve_block_anchor( $attrs );
			if ( '' !== $anchor && $anchor === $fragment ) {
				return rest_ensure_response(
					array(
						'pageId'     => (int) $page->ID,
						'blockId'    => isset( $attrs['wpMemBlockId'] ) ? (string) $attrs['wpMemBlockId'] : '',
						'blockIndex' => (int) $index,
						'blockType'  => (string) $block['blockName'],
						'anchor'     => $anchor,
					)
				);
			}
		}

		return new WP_Error( 'wp_mem_block_not_found', __( 'Block not found.', 'wp-mem' ), array( 'status' => 404 ) );
	}
}

if ( ! function_exists( 'wp_mem_feature_27_enqueue_editor_assets' ) ) {
	/**
	 * Enqueue the block editor script adding the Copy link block menu action.
	 *
	 * @return void
	 */
	function wp_mem_feature_27_enqueue_editor_assets() {
		if ( ! defined( 'WP_MEM_URL' ) || ! defined( 'WP_MEM_DIR' ) ) {
			return;
		}

		$script_path = WP_MEM_DIR . 'assets/features/27.js';
		if ( ! file_exists( $script_path ) ) {
			return;
		}

		wp_enqueue_script(
			'wp-mem-feature-27-editor',
			WP_MEM_URL . 'assets/features/27.js',
			array( 'wp-hooks', 'wp-compose', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-data', 'wp-i18n' ),
			(string) filemtime( $script_path ),
			true
		);

		wp_localize_script(
			'wp-mem-feature-27-editor',
			'wpMemBlockAnchors',
			array(
				'linkableBlocks' => array_values( wp_mem_feature_27_get_linkable_blocks() ),
			)
		);
	}
}

if ( ! function_exists( 'wp_mem_feature_27_enqueue_frontend_assets' ) ) {
	/**
	 * Enqueue frontend fragment scroll helper on singular pages.
	 *
	 * @return void
	 */
	function wp_mem_feature_27_enqueue_frontend_assets() {
		if ( ! is_user_logged_in() || is_admin() || ! is_singular( 'page' ) ) {
			return;
		}

		if ( ! defined( 'WP_MEM_URL' ) || ! defined( 'WP_MEM_DIR' ) ) {
			return;
		}

		$script_path = WP_MEM_DIR . 'assets/features/27.js';
		if ( ! file_exists( $script_path ) ) {
			return;
		}

		wp_enqueue_script(
			'wp-mem-feature-27-frontend',
			WP_MEM_URL . 'assets/features/27.js',
			array(),
			(string) filemtime( $script_path ),
			true
		);
	}
}

add_filter( 'wp_insert_post_data', 'wp_mem_feature_27_ensure_block_ids_on_save', 10, 2 );
add_filter( 'render_block', 'wp_mem_feature_27_inject_block_anchor', 10, 2 );
add_action( 'enqueue_block_editor_assets', 'wp_mem_feature_27_enqueue_editor_assets' );
add_action( 'wp_enqueue_scripts', 'wp_mem_feature_27_enqueue_frontend_assets' );
add_action( 'rest_api_init', 'wp_mem_feature_27_register_rest_routes' );
