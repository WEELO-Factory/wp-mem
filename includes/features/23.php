<?php
/**
 * Issue #23: Extend page copying to duplicate a page in one action.
 *
 * Adds a one-action Duplicate menu item in both the Pages list table and the
 * block editor, preserving nested blocks, media references, allowed page
 * settings, parent hierarchy, and access restrictions while generating a
 * unique slug and fresh persistent block IDs.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'wp_mem_feature_23_can_read_source_page' ) ) {
	/**
	 * Verify whether a user has read access to a source page without widening access.
	 *
	 * @param WP_Post $post    Source page post object.
	 * @param int     $user_id WordPress user ID.
	 * @return bool
	 */
	function wp_mem_feature_23_can_read_source_page( $post, $user_id ) {
		if ( ! ( $post instanceof WP_Post ) || 'page' !== $post->post_type ) {
			return false;
		}

		if ( 'trash' === $post->post_status || 'auto-draft' === $post->post_status ) {
			return false;
		}

		$user_id = absint( $user_id );
		if ( $user_id <= 0 ) {
			return false;
		}

		if ( ! user_can( $user_id, 'read_post', $post->ID ) ) {
			return false;
		}

		$is_author  = (int) $post->post_author === $user_id;
		$visibility = get_post_meta( $post->ID, '_wp_mem_visibility', true );
		$is_private = ( 'private' === $post->post_status ) || ( 'private' === $visibility );

		if ( $is_private ) {
			$allowed_users = get_post_meta( $post->ID, '_wp_mem_allowed_user_ids', true );
			if ( is_array( $allowed_users ) && ! empty( $allowed_users ) ) {
				$allowed_ids = array_map( 'absint', $allowed_users );
				if ( ! $is_author && ! in_array( $user_id, $allowed_ids, true ) ) {
					return false;
				}
			} elseif ( ! $is_author && ! user_can( $user_id, 'read_private_pages' ) ) {
				return false;
			}
		}

		if ( ! in_array( $post->post_status, array( 'publish', 'private' ), true ) ) {
			if ( ! user_can( $user_id, 'edit_post', $post->ID ) ) {
				return false;
			}
		}

		return true;
	}
}

if ( ! function_exists( 'wp_mem_feature_23_can_duplicate_page' ) ) {
	/**
	 * Check source read access, draft creation capability, and parent access.
	 *
	 * @param WP_Post|int $post    Source page object or ID.
	 * @param int         $user_id WordPress user ID.
	 * @return bool
	 */
	function wp_mem_feature_23_can_duplicate_page( $post, $user_id = 0 ) {
		$source  = $post instanceof WP_Post ? $post : get_post( absint( $post ) );
		$user_id = $user_id > 0 ? absint( $user_id ) : get_current_user_id();

		if ( ! wp_mem_feature_23_can_read_source_page( $source, $user_id ) ) {
			return false;
		}

		$post_type_object = get_post_type_object( 'page' );
		if ( ! $post_type_object || empty( $post_type_object->cap->create_posts ) ) {
			return false;
		}

		if ( ! user_can( $user_id, $post_type_object->cap->create_posts ) ) {
			return false;
		}

		if ( (int) $source->post_parent > 0 ) {
			$parent = get_post( (int) $source->post_parent );
			if ( $parent instanceof WP_Post && ! wp_mem_feature_23_can_read_source_page( $parent, $user_id ) ) {
				return false;
			}
		}

		return true;
	}
}

if ( ! function_exists( 'wp_mem_feature_23_generate_block_id' ) ) {
	/**
	 * Generate a fresh persistent block identifier for duplicated blocks.
	 *
	 * @return string
	 */
	function wp_mem_feature_23_generate_block_id() {
		try {
			return 'b-' . bin2hex( random_bytes( 5 ) );
		} catch ( Exception $e ) {
			return 'b-' . substr( md5( uniqid( '', true ) ), 0, 10 );
		}
	}
}

if ( ! function_exists( 'wp_mem_feature_23_clone_blocks_with_fresh_ids' ) ) {
	/**
	 * Recursively clone parsed blocks, generating fresh block IDs while retaining media references.
	 *
	 * @param array $blocks Parsed Gutenberg blocks.
	 * @return array
	 */
	function wp_mem_feature_23_clone_blocks_with_fresh_ids( array $blocks ) {
		$cloned = array();

		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			if ( isset( $block['attrs'] ) && is_array( $block['attrs'] ) ) {
				if ( isset( $block['attrs']['wpMemBlockId'] ) && '' !== $block['attrs']['wpMemBlockId'] ) {
					$block['attrs']['wpMemBlockId'] = wp_mem_feature_23_generate_block_id();
				}
				if ( isset( $block['attrs']['blockId'] ) && '' !== $block['attrs']['blockId'] ) {
					$block['attrs']['blockId'] = wp_mem_feature_23_generate_block_id();
				}
			}

			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$block['innerBlocks'] = wp_mem_feature_23_clone_blocks_with_fresh_ids( $block['innerBlocks'] );
			}

			$cloned[] = $block;
		}

		return $cloned;
	}
}

if ( ! function_exists( 'wp_mem_feature_23_duplicate_page' ) ) {
	/**
	 * Duplicate a page into a new independent draft with preserved settings and access restrictions.
	 *
	 * @param int $source_id Source page ID.
	 * @param int $user_id   Actor user ID.
	 * @return int|WP_Error New draft page ID or WP_Error.
	 */
	function wp_mem_feature_23_duplicate_page( $source_id, $user_id = 0 ) {
		$source_id = absint( $source_id );
		$user_id   = $user_id > 0 ? absint( $user_id ) : get_current_user_id();
		$source    = get_post( $source_id );

		if ( ! wp_mem_feature_23_can_duplicate_page( $source, $user_id ) ) {
			return new WP_Error(
				'wp_mem_forbidden',
				__( 'You are not allowed to duplicate this page.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}

		$post_content = $source->post_content;
		if ( function_exists( 'parse_blocks' ) && function_exists( 'serialize_blocks' ) && has_blocks( $post_content ) ) {
			$parsed       = parse_blocks( $post_content );
			$cloned       = wp_mem_feature_23_clone_blocks_with_fresh_ids( $parsed );
			$post_content = serialize_blocks( $cloned );
		}

		$base_slug   = '' !== $source->post_name ? $source->post_name . '-copy' : sanitize_title( $source->post_title . '-copy' );
		// Request uniqueness with 'publish' because WordPress skips slug deduplication for drafts.
		$unique_slug = wp_unique_post_slug(
			$base_slug,
			0,
			'publish',
			'page',
			(int) $source->post_parent
		);

		$new_post_args = array(
			'post_type'      => 'page',
			'post_status'    => 'draft',
			'post_title'     => sprintf(
				/* translators: %s: Original page title. */
				__( 'Copy of %s', 'wp-mem' ),
				$source->post_title
			),
			'post_name'      => $unique_slug,
			'post_content'   => $post_content,
			'post_excerpt'   => $source->post_excerpt,
			'post_parent'    => (int) $source->post_parent,
			'post_author'    => $user_id,
			'post_password'  => $source->post_password,
			'menu_order'     => (int) $source->menu_order,
			'comment_status' => $source->comment_status,
			'ping_status'    => $source->ping_status,
		);

		$previous_duplicating               = ! empty( $GLOBALS['wp_mem_duplicating_page'] );
		$GLOBALS['wp_mem_duplicating_page'] = true;
		try {
			$new_post_id = wp_insert_post( wp_slash( $new_post_args ), true );
		} finally {
			$GLOBALS['wp_mem_duplicating_page'] = $previous_duplicating;
		}
		if ( is_wp_error( $new_post_id ) ) {
			return $new_post_id;
		}

		// Copy allowed layout, media, and access control metadata while skipping internal/index meta.
		$excluded_meta_keys = array(
			'_edit_lock',
			'_edit_last',
			'_wp_old_slug',
			'_wp_old_date',
			'_wp_trash_meta_status',
			'_wp_trash_meta_time',
			'_wp_desired_post_slug',
			'_wp_mem_outgoing_links',
			'_wp_mem_backlink_sources',
			'_wp_mem_initial_access_policy',
			'_wp_mem_initial_access_applied',
			'_wp_mem_initial_access_private',
		);

		$source_meta = get_post_meta( $source->ID );
		if ( is_array( $source_meta ) ) {
			foreach ( $source_meta as $meta_key => $meta_values ) {
				if ( in_array( $meta_key, $excluded_meta_keys, true ) ) {
					continue;
				}
				if ( ! is_array( $meta_values ) ) {
					continue;
				}
				foreach ( $meta_values as $raw_value ) {
					add_post_meta( $new_post_id, $meta_key, wp_slash( maybe_unserialize( $raw_value ) ) );
				}
			}
		}

		// Explicitly preserve private visibility metadata so duplicating never widens access.
		$source_visibility = get_post_meta( $source->ID, '_wp_mem_visibility', true );
		if ( 'private' === $source->post_status || 'private' === $source_visibility ) {
			update_post_meta( $new_post_id, '_wp_mem_visibility', 'private' );
		}

		// Copy taxonomy terms assigned to the page if any.
		$taxonomies = get_object_taxonomies( 'page' );
		if ( is_array( $taxonomies ) ) {
			foreach ( $taxonomies as $taxonomy ) {
				$terms = wp_get_object_terms( $source->ID, $taxonomy, array( 'fields' => 'ids' ) );
				if ( ! is_wp_error( $terms ) && ! empty( $terms ) ) {
					wp_set_object_terms( $new_post_id, $terms, $taxonomy );
				}
			}
		}

		/**
		 * Fires after a page has been duplicated into a new draft.
		 *
		 * @param int $new_post_id Newly created draft page ID.
		 * @param int $source_id   Original page ID.
		 * @param int $user_id     Acting user ID.
		 */
		do_action( 'wp_mem_page_duplicated', $new_post_id, $source->ID, $user_id );

		return (int) $new_post_id;
	}
}

if ( ! function_exists( 'wp_mem_feature_23_page_row_actions' ) ) {
	/**
	 * Add a Duplicate action link to the Pages list table row actions.
	 *
	 * @param array   $actions Existing row action links.
	 * @param WP_Post $post    Current page object.
	 * @return array
	 */
	function wp_mem_feature_23_page_row_actions( $actions, $post ) {
		if ( ! ( $post instanceof WP_Post ) || 'page' !== $post->post_type ) {
			return $actions;
		}

		if ( ! wp_mem_feature_23_can_duplicate_page( $post, get_current_user_id() ) ) {
			return $actions;
		}

		$duplicate_url = wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'wp_mem_duplicate_page',
					'post'   => $post->ID,
				),
				admin_url( 'admin.php' )
			),
			'wp_mem_duplicate_page_' . $post->ID
		);

		$actions['wp_mem_duplicate'] = sprintf(
			'<a href="%1$s" aria-label="%2$s">%3$s</a>',
			esc_url( $duplicate_url ),
			esc_attr(
				sprintf(
					/* translators: %s: Page title. */
					__( 'Duplicate &#8220;%s&#8221;', 'wp-mem' ),
					_draft_or_post_title( $post )
				)
			),
			esc_html__( 'Duplicate', 'wp-mem' )
		);

		return $actions;
	}
}

if ( ! function_exists( 'wp_mem_feature_23_handle_admin_duplicate' ) ) {
	/**
	 * Handle admin_action_wp_mem_duplicate_page requests with nonce and capability checks.
	 *
	 * @return void
	 */
	function wp_mem_feature_23_handle_admin_duplicate() {
		$post_id = isset( $_GET['post'] ) ? absint( wp_unslash( $_GET['post'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $post_id <= 0 ) {
			wp_die( esc_html__( 'Invalid page request.', 'wp-mem' ), 400 );
		}

		check_admin_referer( 'wp_mem_duplicate_page_' . $post_id );

		$new_post_id = wp_mem_feature_23_duplicate_page( $post_id, get_current_user_id() );
		if ( is_wp_error( $new_post_id ) ) {
			$error_data = $new_post_id->get_error_data();
			$status     = is_array( $error_data ) && isset( $error_data['status'] ) ? (int) $error_data['status'] : 403;
			wp_die( esc_html__( 'You are not allowed to duplicate this page.', 'wp-mem' ), $status );
		}

		$edit_url = get_edit_post_link( $new_post_id, 'raw' );
		if ( empty( $edit_url ) ) {
			$edit_url = admin_url( 'edit.php?post_type=page' );
		}

		wp_safe_redirect( $edit_url );
		exit;
	}
}

if ( ! function_exists( 'wp_mem_feature_23_register_rest_routes' ) ) {
	/**
	 * Register REST API route for one-action page duplication.
	 *
	 * @return void
	 */
	function wp_mem_feature_23_register_rest_routes() {
		register_rest_route(
			'wp-mem/v1',
			'/pages/(?P<id>\d+)/duplicate',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'wp_mem_feature_23_rest_duplicate_page',
				'permission_callback' => 'wp_mem_feature_23_rest_duplicate_permission',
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

if ( ! function_exists( 'wp_mem_feature_23_rest_duplicate_permission' ) ) {
	/**
	 * Permission callback for POST /wp-mem/v1/pages/{id}/duplicate.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return true|WP_Error
	 */
	function wp_mem_feature_23_rest_duplicate_permission( WP_REST_Request $request ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				'wp_mem_forbidden',
				__( 'You are not allowed to duplicate this page.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}

		$source_id = absint( $request['id'] );
		if ( ! wp_mem_feature_23_can_duplicate_page( $source_id, get_current_user_id() ) ) {
			return new WP_Error(
				'wp_mem_forbidden',
				__( 'You are not allowed to duplicate this page.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}
}

if ( ! function_exists( 'wp_mem_feature_23_rest_duplicate_page' ) ) {
	/**
	 * REST handler to duplicate a page and return the new draft details.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	function wp_mem_feature_23_rest_duplicate_page( WP_REST_Request $request ) {
		$source_id   = absint( $request['id'] );
		$new_post_id = wp_mem_feature_23_duplicate_page( $source_id, get_current_user_id() );

		if ( is_wp_error( $new_post_id ) ) {
			return $new_post_id;
		}

		$new_post = get_post( $new_post_id );

		return new WP_REST_Response(
			array(
				'id'       => $new_post_id,
				'title'    => $new_post ? $new_post->post_title : '',
				'slug'     => $new_post ? $new_post->post_name : '',
				'status'   => $new_post ? $new_post->post_status : 'draft',
				'parentId' => $new_post ? (int) $new_post->post_parent : 0,
				'editUrl'  => get_edit_post_link( $new_post_id, 'raw' ),
			),
			201
		);
	}
}

if ( ! function_exists( 'wp_mem_feature_23_enqueue_editor_assets' ) ) {
	/**
	 * Enqueue the block editor script for one-action page duplication.
	 *
	 * @return void
	 */
	function wp_mem_feature_23_enqueue_editor_assets() {
		if ( ! defined( 'WP_MEM_URL' ) || ! defined( 'WP_MEM_DIR' ) ) {
			return;
		}

		$script_path = WP_MEM_DIR . 'assets/features/23.js';
		if ( ! file_exists( $script_path ) ) {
			return;
		}

		$version = (string) filemtime( $script_path );

		wp_enqueue_script(
			'wp-mem-feature-23',
			WP_MEM_URL . 'assets/features/23.js',
			array( 'wp-plugins', 'wp-element', 'wp-components', 'wp-data', 'wp-api-fetch', 'wp-i18n', 'wp-editor' ),
			$version,
			true
		);
	}
}

add_filter( 'page_row_actions', 'wp_mem_feature_23_page_row_actions', 10, 2 );
add_action( 'admin_action_wp_mem_duplicate_page', 'wp_mem_feature_23_handle_admin_duplicate' );
add_action( 'rest_api_init', 'wp_mem_feature_23_register_rest_routes' );
add_action( 'enqueue_block_editor_assets', 'wp_mem_feature_23_enqueue_editor_assets' );
