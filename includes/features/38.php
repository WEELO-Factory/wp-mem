<?php
/**
 * Feature #38 / #498: Extend linked pages into a shared wiki with per-handbook
 * custom sections, uncategorized page support, and independent review status.
 *
 * Provides WordPress page post-meta persistence for per-handbook section
 * definitions, page section assignments, verification/review state, strict
 * per-user capability filtering, REST API endpoints, page editor meta box,
 * Pages list column, Wiki Index admin screen, and shortcode rendering.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_Mem_Feature_38_Wiki' ) ) {
	/**
	 * Shared wiki index, per-handbook custom sections, and review workflow runtime.
	 */
	final class WP_Mem_Feature_38_Wiki {
		const OPTION_ROOT_PAGE_ID = 'wp_mem_wiki_root_page_id';

		const META_HOME          = '_wp_mem_wiki_home';
		const META_SECTIONS      = '_wp_mem_wiki_sections';
		const META_SECTION_HOME  = '_wp_mem_wiki_section_home';
		const META_CATEGORY      = '_wp_mem_wiki_category';
		const META_REVIEW_STATUS = '_wp_mem_wiki_review_status';
		const META_REVIEWED_BY   = '_wp_mem_wiki_reviewed_by';
		const META_REVIEWED_AT   = '_wp_mem_wiki_reviewed_at';
		const META_REVIEW_NOTE   = '_wp_mem_wiki_review_note';

		const REST_NAMESPACE = 'wp-mem/v1';
		const MENU_SLUG      = 'wp-mem-wiki';
		const SCRIPT_HANDLE  = 'wp-mem-feature-38-wiki';

		const VALID_CATEGORIES = array( 'guide', 'policy', 'decision' );
		const VALID_STATUSES   = array( 'verified', 'needs_review' );

		const SECTION_UNCATEGORIZED    = 'uncategorized';
		const RESERVED_SECTION_KEYS    = array( 'all', 'uncategorized', 'none' );
		const RESERVED_SECTION_LABELS  = array( 'all', 'uncategorized' );
		const MAX_SECTION_LABEL_LENGTH = 80;
		const MAX_SECTIONS_PER_WIKI    = 50;

		const CATEGORY_TO_SECTION = array(
			'guide'    => 'guides',
			'policy'   => 'policies',
			'decision' => 'decisions',
		);

		const SECTION_TO_LEGACY_CATEGORY = array(
			'guides'    => 'guide',
			'policies'  => 'policy',
			'decisions' => 'decision',
		);

		/**
		 * Register all WordPress hooks for the wiki feature.
		 */
		public static function init() {
			add_action( 'init', array( __CLASS__, 'register_meta' ) );
			add_action( 'init', array( __CLASS__, 'register_shortcode' ) );
			add_action( 'rest_api_init', array( __CLASS__, 'register_rest_routes' ) );
			add_filter( 'rest_prepare_page', array( __CLASS__, 'filter_page_section_meta' ), 10, 2 );
			add_filter( 'rest_pre_insert_page', array( __CLASS__, 'skip_unchanged_section_meta' ), 10, 2 );
			add_filter( 'page_attributes_dropdown_pages_args', array( __CLASS__, 'include_current_parent_choice' ), 10, 2 );
			add_filter( 'wp_insert_post_parent', array( __CLASS__, 'resolve_current_parent_choice' ), 5, 3 );
			add_action( 'add_meta_boxes', array( __CLASS__, 'register_meta_box' ) );
			add_action( 'save_post_page', array( __CLASS__, 'save_meta_box' ), 10, 2 );
			add_action( 'post_updated', array( __CLASS__, 'handle_page_moved' ), 25, 3 );
			add_action( 'admin_menu', array( __CLASS__, 'register_admin_page' ) );
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
			add_action( 'admin_post_wp_mem_wiki_set_review', array( __CLASS__, 'handle_admin_post_review' ) );
			add_action( 'admin_post_wp_mem_wiki_set_section', array( __CLASS__, 'handle_admin_post_section' ) );
			add_action( 'admin_post_wp_mem_wiki_manage_sections', array( __CLASS__, 'handle_admin_post_manage_sections' ) );
			add_action( 'admin_post_wp_mem_wiki_set_root', array( __CLASS__, 'handle_admin_post_root' ) );
			add_action( 'admin_post_wp_mem_wiki_set_home', array( __CLASS__, 'handle_admin_post_home' ) );
			add_filter( 'the_content', array( __CLASS__, 'maybe_append_home_index_to_content' ), 30 );
			add_filter( 'manage_pages_columns', array( __CLASS__, 'add_pages_column' ) );
			add_action( 'manage_pages_custom_column', array( __CLASS__, 'render_pages_column' ), 10, 2 );
		}

		/**
		 * Register wiki post meta on WordPress pages with editor capability checks.
		 */
		public static function register_meta() {
			// A meta auth callback controls writes. Limit reads to core's edit context too.
			$edit_only     = array( 'schema' => array( 'context' => array( 'edit' ) ) );
			$auth_callback = static function ( $allowed, $meta_key, $post_id ) {
				return self::can_review_page( (int) $post_id );
			};

			register_post_meta(
				'page',
				self::META_HOME,
				array(
					'type'              => 'boolean',
					'single'            => true,
					'default'           => false,
					'show_in_rest'      => $edit_only,
					'sanitize_callback' => array( __CLASS__, 'sanitize_wiki_home' ),
					'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
						return self::can_manage_wiki_home( (int) $post_id );
					},
				)
			);

			// Gutenberg echoes edit-context meta on ordinary page saves. Only
			// the wiki operations should change definitions and assignment origins.
			register_post_meta(
				'page',
				self::META_SECTIONS,
				array(
					'type'              => 'array',
					'single'            => true,
					'show_in_rest'      => false,
					'sanitize_callback' => array( __CLASS__, 'sanitize_sections_meta' ),
					'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
						return self::can_manage_sections( (int) $post_id );
					},
				)
			);

			register_post_meta(
				'page',
				self::META_SECTION_HOME,
				array(
					'type'              => 'integer',
					'single'            => true,
					'default'           => 0,
					'show_in_rest'      => false,
					'sanitize_callback' => 'absint',
					'auth_callback'     => $auth_callback,
				)
			);

			register_post_meta(
				'page',
				self::META_CATEGORY,
				array(
					'type'              => 'string',
					'single'            => true,
					'default'           => '',
					'show_in_rest'      => $edit_only,
					'sanitize_callback' => array( __CLASS__, 'sanitize_category' ),
					'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
						return self::can_review_page( $post_id ) && self::can_access_sections( self::get_owning_wiki_home_id( $post_id ) );
					},
				)
			);

			register_post_meta(
				'page',
				self::META_REVIEW_STATUS,
				array(
					'type'              => 'string',
					'single'            => true,
					'default'           => '',
					'show_in_rest'      => $edit_only,
					'sanitize_callback' => array( __CLASS__, 'sanitize_review_status' ),
					'auth_callback'     => $auth_callback,
				)
			);

			register_post_meta(
				'page',
				self::META_REVIEWED_BY,
				array(
					'type'              => 'integer',
					'single'            => true,
					'default'           => 0,
					'show_in_rest'      => $edit_only,
					'sanitize_callback' => 'absint',
					'auth_callback'     => $auth_callback,
				)
			);

			register_post_meta(
				'page',
				self::META_REVIEWED_AT,
				array(
					'type'              => 'string',
					'single'            => true,
					'default'           => '',
					'show_in_rest'      => $edit_only,
					'sanitize_callback' => 'sanitize_text_field',
					'auth_callback'     => $auth_callback,
				)
			);

			register_post_meta(
				'page',
				self::META_REVIEW_NOTE,
				array(
					'type'              => 'string',
					'single'            => true,
					'default'           => '',
					'show_in_rest'      => $edit_only,
					'sanitize_callback' => 'sanitize_textarea_field',
					'auth_callback'     => $auth_callback,
				)
			);
		}

		/**
		 * Keep a private handbook's section key out of the core page edit response.
		 *
		 * @param WP_REST_Response $response Prepared page.
		 * @param WP_Post          $post     Page being edited.
		 * @return WP_REST_Response
		 */
		public static function filter_page_section_meta( $response, $post ) {
			if ( isset( $response->data['meta'][ self::META_CATEGORY ] ) && ! self::can_access_sections( self::get_owning_wiki_home_id( $post->ID ) ) ) {
				unset( $response->data['meta'][ self::META_CATEGORY ] );
			}
			return $response;
		}

		/**
		 * Gutenberg can send a snapshot of page metadata long after the section
		 * changed. Core would reapply that snapshot after post_updated. Preserve
		 * initial assignments and explicit category-only REST updates.
		 *
		 * @param stdClass|WP_Error $prepared Page prepared for update.
		 * @param WP_REST_Request   $request  Page request.
		 * @return stdClass|WP_Error
		 */
		public static function skip_unchanged_section_meta( $prepared, $request ) {
			$meta = $request->get_param( 'meta' );
			if ( empty( $prepared->ID ) || ! is_array( $meta ) || ! array_key_exists( self::META_CATEGORY, $meta ) ) {
				return $prepared;
			}

			// Core supplies ID, post_type and a null page_template even for a
			// metadata-only patch. Leave explicit writes to the meta auth callback.
			$edits = array_diff_key( (array) $prepared, array( 'ID' => true, 'post_type' => true, 'page_template' => true ) );
			if ( $edits || count( $meta ) > 1 ) {
				unset( $meta[ self::META_CATEGORY ] );
				$request->set_param( 'meta', $meta );
			}
			return $prepared;
		}

		/**
		 * Register shortcode for embedding the capability-filtered wiki index.
		 */
		public static function register_shortcode() {
			add_shortcode( 'wp_mem_wiki_index', array( __CLASS__, 'render_shortcode' ) );
		}

		/**
		 * Sanitize boolean wiki home flag.
		 *
		 * @param mixed $value Raw flag value.
		 * @return bool
		 */
		public static function sanitize_wiki_home( $value ) {
			if ( is_bool( $value ) ) {
				return $value;
			}
			if ( is_int( $value ) || is_float( $value ) ) {
				return 1 === (int) $value;
			}
			if ( is_string( $value ) ) {
				$lower = strtolower( trim( $value ) );
				return in_array( $lower, array( '1', 'true', 'yes', 'on' ), true );
			}
			return false;
		}

		/**
		 * Return the default section definitions (Guides, Policies, Decisions).
		 *
		 * @return array<int, array{key: string, label: string, legacyCategory: string}>
		 */
		public static function default_sections() {
			return array(
				array(
					'key'            => 'guides',
					'label'          => __( 'Guides', 'wp-mem' ),
					'legacyCategory' => 'guide',
				),
				array(
					'key'            => 'policies',
					'label'          => __( 'Policies', 'wp-mem' ),
					'legacyCategory' => 'policy',
				),
				array(
					'key'            => 'decisions',
					'label'          => __( 'Decisions', 'wp-mem' ),
					'legacyCategory' => 'decision',
				),
			);
		}

		/**
		 * Lowercase a label using UTF-8 when mbstring is available.
		 *
		 * @param string $value Label string.
		 * @return string
		 */
		private static function lowercase_label( $value ) {
			$str = (string) $value;
			return function_exists( 'mb_strtolower' ) ? mb_strtolower( $str, 'UTF-8' ) : strtolower( $str );
		}

		/**
		 * Measure string length in characters when mbstring is available.
		 *
		 * @param string $value Input string.
		 * @return int
		 */
		private static function label_length( $value ) {
			$str = (string) $value;
			return function_exists( 'mb_strlen' ) ? mb_strlen( $str, 'UTF-8' ) : strlen( $str );
		}

		/**
		 * Normalize a section label by sanitizing and collapsing repeated whitespace.
		 *
		 * @param mixed $raw Raw label input.
		 * @return string
		 */
		public static function normalize_section_label( $raw ) {
			if ( ! is_string( $raw ) && ! is_numeric( $raw ) ) {
				return '';
			}
			$clean = sanitize_text_field( (string) $raw );
			$clean = preg_replace( '/\s+/u', ' ', $clean );
			return trim( (string) $clean );
		}

		/**
		 * Validate a candidate section display label.
		 *
		 * @param mixed $raw Raw label input.
		 * @return string|WP_Error Normalized label or WP_Error.
		 */
		public static function validate_section_label( $raw ) {
			$label = self::normalize_section_label( $raw );
			if ( '' === $label ) {
				return new WP_Error(
					'invalid_section_name',
					__( 'Enter a section name.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}

			if ( self::label_length( $label ) > self::MAX_SECTION_LABEL_LENGTH ) {
				return new WP_Error(
					'invalid_section_name',
					sprintf(
						/* translators: %d: maximum character length. */
						__( 'Section names must be %d characters or fewer.', 'wp-mem' ),
						self::MAX_SECTION_LABEL_LENGTH
					),
					array( 'status' => 400 )
				);
			}

			if ( in_array( self::lowercase_label( $label ), self::RESERVED_SECTION_LABELS, true ) ) {
				return new WP_Error(
					'reserved_section_name',
					__( 'That section name is reserved.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}

			return $label;
		}

		/**
		 * Sanitize a wiki section key (stable identifier).
		 *
		 * @param mixed $value Raw section key.
		 * @return string
		 */
		public static function sanitize_section_key( $value ) {
			$key = is_string( $value ) ? sanitize_key( $value ) : '';
			if ( '' === $key || strlen( $key ) > 64 || in_array( $key, self::RESERVED_SECTION_KEYS, true ) ) {
				return '';
			}
			return $key;
		}

		/**
		 * Sanitize wiki category / section key stored on a page.
		 *
		 * Accepts legacy category values (guide, policy, decision) and custom section keys.
		 *
		 * @param mixed $value Raw category or section key.
		 * @return string
		 */
		public static function sanitize_category( $value ) {
			return self::sanitize_section_key( $value );
		}

		/**
		 * Map a legacy category to the corresponding stable section key.
		 *
		 * @param string $key Section key or legacy category.
		 * @return string
		 */
		public static function canonical_section_key( $key ) {
			$key = strtolower( trim( $key ) );
			return self::CATEGORY_TO_SECTION[ $key ] ?? $key;
		}

		/**
		 * Sanitize the _wp_mem_wiki_sections post meta array on a wiki home page.
		 *
		 * Preserves empty arrays so removing all sections does not revert to defaults.
		 *
		 * @param mixed $value Raw sections meta value.
		 * @return array<int, array{key: string, label: string}>
		 */
		public static function sanitize_sections_meta( $value ) {
			if ( ! is_array( $value ) ) {
				return array();
			}

			$clean       = array();
			$seen_keys   = array();
			$seen_labels = array();

			foreach ( $value as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$key   = self::sanitize_section_key( $item['key'] ?? '' );
				$label = self::normalize_section_label( $item['label'] ?? '' );
				if ( '' === $key || '' === $label || self::label_length( $label ) > self::MAX_SECTION_LABEL_LENGTH ) {
					continue;
				}
				$lower_label = self::lowercase_label( $label );
				if ( in_array( $lower_label, self::RESERVED_SECTION_LABELS, true ) ) {
					continue;
				}
				if ( isset( $seen_keys[ $key ] ) || isset( $seen_labels[ $lower_label ] ) ) {
					continue;
				}
				$seen_keys[ $key ]           = true;
				$seen_labels[ $lower_label ] = true;
				$clean[]                     = array(
					'key'   => $key,
					'label' => $label,
				);
				if ( count( $clean ) >= self::MAX_SECTIONS_PER_WIKI ) {
					break;
				}
			}

			return $clean;
		}

		/**
		 * Sanitize wiki review status value.
		 *
		 * @param mixed $value Raw status.
		 * @return string
		 */
		public static function sanitize_review_status( $value ) {
			$status = is_string( $value ) ? sanitize_key( $value ) : '';
			return in_array( $status, self::VALID_STATUSES, true ) ? $status : '';
		}

		/**
		 * Return the active section definitions for a wiki home page.
		 *
		 * Defaults to Guides, Policies, and Decisions when no custom sections meta has been stored.
		 *
		 * @param int $home_id Wiki home page ID.
		 * @return array<int, array{key: string, label: string, legacyCategory: string|null}>
		 */
		public static function get_sections_for_home( $home_id ) {
			$home_id = absint( $home_id );
			if ( $home_id <= 0 || ! metadata_exists( 'post', $home_id, self::META_SECTIONS ) ) {
				return self::default_sections();
			}

			$raw = get_post_meta( $home_id, self::META_SECTIONS, true );
			if ( ! is_array( $raw ) ) {
				return self::default_sections();
			}

			$sanitized = self::sanitize_sections_meta( $raw );
			$result    = array();
			foreach ( $sanitized as $item ) {
				$key      = $item['key'];
				$result[] = array(
					'key'            => $key,
					'label'          => $item['label'],
					'legacyCategory' => self::SECTION_TO_LEGACY_CATEGORY[ $key ] ?? null,
				);
			}

			return $result;
		}

		/**
		 * Find a section definition matching a section key or legacy category alias.
		 *
		 * @param string                                                                 $section_input Raw section key or legacy category.
		 * @param array<int, array{key: string, label: string, legacyCategory: ?string}> $definitions   Active section definitions.
		 * @return array{key: string, label: string, legacyCategory: ?string}|null
		 */
		public static function find_section_in_definitions( $section_input, array $definitions ) {
			$raw = self::sanitize_category( $section_input );
			if ( '' === $raw ) {
				return null;
			}

			$mapped = self::canonical_section_key( $raw );
			foreach ( $definitions as $def ) {
				if ( $def['key'] === $mapped || $def['key'] === $raw ) {
					return $def;
				}
			}

			return null;
		}

		/**
		 * Generate a stable unique section key within a handbook from a display label.
		 *
		 * @param string   $label         Validated section label.
		 * @param string[] $existing_keys Existing section keys in the handbook.
		 * @return string
		 */
		private static function generate_section_key( $label, array $existing_keys ) {
			$slug = sanitize_key( sanitize_title( $label ) );
			if ( '' === $slug || in_array( $slug, self::RESERVED_SECTION_KEYS, true ) || in_array( $slug, self::VALID_CATEGORIES, true ) ) {
				$slug = 'section-' . substr( md5( self::lowercase_label( $label ) ), 0, 8 );
			}
			if ( strlen( $slug ) > 56 ) {
				$slug = substr( $slug, 0, 56 );
			}

			$candidate = $slug;
			$suffix    = 2;
			while ( in_array( $candidate, $existing_keys, true ) || in_array( $candidate, self::RESERVED_SECTION_KEYS, true ) ) {
				$candidate = $slug . '-' . $suffix;
				++$suffix;
			}

			return $candidate;
		}

		/**
		 * Determine whether a user is allowed to read a given WordPress page.
		 *
		 * Uses the same object-level read decision as the workspace reader (including
		 * active page-scoped sharing grants and password-lock enforcement) so wiki
		 * visibility never disagrees with the workspace document reader.
		 *
		 * @param WP_Post|int $page    Page object or ID.
		 * @param int         $user_id Optional user ID (defaults to current user).
		 * @return bool
		 */
		public static function can_read_page( $page, $user_id = 0 ) {
			$post = $page instanceof WP_Post ? $page : get_post( (int) $page );
			if ( ! $post instanceof WP_Post || 'page' !== $post->post_type ) {
				return false;
			}

			if ( in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
				return false;
			}

			if ( function_exists( 'wp_mem_tree_is_record' ) && wp_mem_tree_is_record( (int) $post->ID ) ) {
				return false;
			}

			$current_user_id  = (int) get_current_user_id();
			$resolved_user_id = $user_id > 0 ? (int) $user_id : $current_user_id;
			$allowed          = false;

			if ( $resolved_user_id <= 0 ) {
				$allowed = 'publish' === $post->post_status
					&& empty( $post->post_password )
					&& ( ! function_exists( 'is_post_publicly_viewable' ) || is_post_publicly_viewable( $post ) );
			} elseif ( ! user_can( $resolved_user_id, 'read' ) ) {
				$allowed = false;
			} elseif ( ! empty( $post->post_password )
				&& ! user_can( $resolved_user_id, 'edit_post', $post->ID )
				&& ( $resolved_user_id !== $current_user_id || ! function_exists( 'post_password_required' ) || post_password_required( $post ) )
			) {
				$allowed = false;
			} elseif ( $resolved_user_id === $current_user_id && function_exists( 'wp_mem_document_can_read' ) ) {
				$allowed = (bool) wp_mem_document_can_read( $post );
			} elseif ( function_exists( 'wp_mem_sharing_can' ) ) {
				$allowed = (bool) wp_mem_sharing_can( $post->ID, 'read', $resolved_user_id );
			} elseif ( 'publish' === $post->post_status || 'private' === $post->post_status ) {
				$allowed = user_can( $resolved_user_id, 'read_post', $post->ID );
			} else {
				// Drafts, pending, future, and custom non-published statuses require edit capability.
				$allowed = user_can( $resolved_user_id, 'edit_post', $post->ID );
			}

			/**
			 * Filter whether a user can read a page in the wp-mem wiki index.
			 *
			 * @param bool $allowed          Default workspace/WordPress capability result.
			 * @param int  $page_id          Page post ID.
			 * @param int  $resolved_user_id User ID being evaluated.
			 */
			return (bool) apply_filters( 'wp_mem_user_can_read_page', $allowed, (int) $post->ID, $resolved_user_id );
		}

		/**
		 * Determine whether a user is allowed to change wiki review status or section assignment for a page.
		 *
		 * @param int $page_id Page ID.
		 * @param int $user_id Optional user ID (defaults to current user).
		 * @return bool
		 */
		public static function can_review_page( $page_id, $user_id = 0 ) {
			$post = get_post( (int) $page_id );
			if ( ! $post instanceof WP_Post || 'page' !== $post->post_type || 'trash' === $post->post_status ) {
				return false;
			}

			if ( function_exists( 'wp_mem_tree_is_record' ) && wp_mem_tree_is_record( (int) $post->ID ) ) {
				return false;
			}

			$resolved_user_id = $user_id > 0 ? (int) $user_id : get_current_user_id();
			if ( $resolved_user_id <= 0 ) {
				return false;
			}

			$allowed = user_can( $resolved_user_id, 'edit_post', $post->ID );

			/**
			 * Filter whether a user can update wiki review state or section assignment for a page.
			 *
			 * @param bool $allowed          Default edit_post capability result.
			 * @param int  $page_id          Page post ID.
			 * @param int  $resolved_user_id User ID being evaluated.
			 */
			return (bool) apply_filters( 'wp_mem_user_can_review_wiki_page', $allowed, (int) $post->ID, $resolved_user_id );
		}

		/**
		 * Determine whether a page is eligible for wiki membership or wiki home mode.
		 *
		 * Excludes non-pages, database records, trashed pages, auto-drafts, and revisions/inherit.
		 *
		 * @param WP_Post|int $page Page object or ID.
		 * @return bool
		 */
		public static function is_eligible_page( $page ) {
			$post = $page instanceof WP_Post ? $page : get_post( (int) $page );
			if ( ! $post instanceof WP_Post || 'page' !== $post->post_type ) {
				return false;
			}

			if ( in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
				return false;
			}

			if ( function_exists( 'wp_mem_tree_is_record' ) && wp_mem_tree_is_record( (int) $post->ID ) ) {
				return false;
			}

			return true;
		}

		/**
		 * Determine whether a user is allowed to enable or undo wiki home mode on a page.
		 *
		 * Requires both wiki configuration rights (`edit_pages`) and edit access to the
		 * specific eligible page without widening access to restricted or locked pages.
		 *
		 * @param int $page_id Page ID.
		 * @param int $user_id Optional user ID (defaults to current user).
		 * @return bool
		 */
		public static function can_manage_wiki_home( $page_id, $user_id = 0 ) {
			$post = get_post( (int) $page_id );
			if ( ! $post instanceof WP_Post || ! self::is_eligible_page( $post ) ) {
				return false;
			}

			$resolved_user_id = $user_id > 0 ? (int) $user_id : (int) get_current_user_id();
			if ( $resolved_user_id <= 0 ) {
				return false;
			}

			$has_config_rights = user_can( $resolved_user_id, 'edit_pages' );
			$has_page_edit     = user_can( $resolved_user_id, 'edit_post', $post->ID )
				|| ( function_exists( 'wp_mem_sharing_can' ) && (bool) wp_mem_sharing_can( $post->ID, 'edit', $resolved_user_id ) );
			$allowed           = $has_config_rights && $has_page_edit && self::can_read_page( $post, $resolved_user_id );

			/**
			 * Filter whether a user can enable or undo wiki home mode on a page.
			 *
			 * @param bool $allowed          Default configuration + page-edit capability result.
			 * @param int  $page_id          Page post ID.
			 * @param int  $resolved_user_id User ID being evaluated.
			 */
			return (bool) apply_filters( 'wp_mem_user_can_manage_wiki_home', $allowed, (int) $post->ID, $resolved_user_id );
		}

		/**
		 * Check whether a page is explicitly opted in as a wiki home via `_wp_mem_wiki_home`.
		 *
		 * @param WP_Post|int $page Page object or ID.
		 * @return bool
		 */
		public static function is_explicit_home( $page ) {
			$post = $page instanceof WP_Post ? $page : get_post( (int) $page );
			if ( ! $post instanceof WP_Post || ! self::is_eligible_page( $post ) ) {
				return false;
			}

			return self::sanitize_wiki_home( get_post_meta( $post->ID, self::META_HOME, true ) );
		}

		/**
		 * Check whether a page is the legacy site-wide configured wiki root.
		 *
		 * @param WP_Post|int $page Page object or ID.
		 * @return bool
		 */
		public static function is_configured_root( $page ) {
			$root_id = self::get_root_page_id();
			if ( $root_id <= 0 ) {
				return false;
			}

			$post = $page instanceof WP_Post ? $page : get_post( (int) $page );
			return $post instanceof WP_Post && (int) $post->ID === $root_id && self::is_eligible_page( $post );
		}

		/**
		 * Check whether a page acts as a wiki home (explicit home or legacy configured root).
		 *
		 * @param WP_Post|int $page Page object or ID.
		 * @return bool
		 */
		public static function is_wiki_home( $page ) {
			return self::is_explicit_home( $page ) || self::is_configured_root( $page );
		}

		/**
		 * Detect an index in the viewer's rendered content, including synced patterns.
		 * For operations that do not render a document, check the authored shortcode.
		 *
		 * @param WP_Post     $page          Page post object.
		 * @param string|null $rendered_html Rendered content, when available.
		 * @return bool
		 */
		public static function has_embedded_index( WP_Post $page, $rendered_html = null ) {
			if ( null !== $rendered_html ) {
				if ( ! str_contains( $rendered_html, 'wp-mem-wiki-embedded-index' ) ) {
					return false;
				}
				$tags = new WP_HTML_Tag_Processor( $rendered_html );
				return $tags->next_tag( array( 'class_name' => 'wp-mem-wiki-embedded-index' ) );
			}
			return function_exists( 'has_shortcode' ) && has_shortcode( (string) $page->post_content, 'wp_mem_wiki_index' );
		}

		/**
		 * Return the list of readable wiki homes ({id, title}) for the given or current viewer.
		 *
		 * Combines the existing configured site-wide root (when readable) and all readable
		 * explicit `_wp_mem_wiki_home` pages in deterministic order without duplicates or
		 * disclosure of restricted homes.
		 *
		 * @param int $user_id Optional viewer user ID (defaults to current user).
		 * @return array<int, array{id: int, title: string}>
		 */
		public static function get_readable_homes( $user_id = 0 ) {
			$resolved_user_id = $user_id > 0 ? (int) $user_id : (int) get_current_user_id();
			if ( $resolved_user_id <= 0 ) {
				return array();
			}

			$homes = array();
			$seen  = array();

			$configured_id = self::get_root_page_id();
			if ( $configured_id > 0 ) {
				$configured_post = get_post( $configured_id );
				if ( $configured_post instanceof WP_Post && self::can_read_page( $configured_post, $resolved_user_id ) ) {
					$seen[ (int) $configured_post->ID ] = true;
					$homes[]                            = array(
						'id'    => (int) $configured_post->ID,
						'title' => self::safe_page_title( $configured_post ),
					);
				}
			}

			$candidates = get_posts(
				array(
					'post_type'      => 'page',
					'post_status'    => array( 'publish', 'private', 'draft', 'pending', 'future' ),
					'posts_per_page' => -1,
					'meta_key'       => self::META_HOME,
					'orderby'        => array(
						'menu_order' => 'ASC',
						'title'      => 'ASC',
						'ID'         => 'ASC',
					),
					'no_found_rows'  => true,
				)
			);

			foreach ( $candidates as $candidate ) {
				if ( ! $candidate instanceof WP_Post ) {
					continue;
				}
				$candidate_id = (int) $candidate->ID;
				if ( isset( $seen[ $candidate_id ] ) ) {
					continue;
				}
				if ( ! self::is_explicit_home( $candidate ) || ! self::can_read_page( $candidate, $resolved_user_id ) ) {
					continue;
				}
				$seen[ $candidate_id ] = true;
				$homes[]               = array(
					'id'    => $candidate_id,
					'title' => self::safe_page_title( $candidate ),
				);
			}

			return $homes;
		}

		/**
		 * Determine whether a user can add, rename, or remove section definitions on a wiki home.
		 *
		 * @param int $home_id Wiki home page ID.
		 * @param int $user_id Optional user ID (defaults to current user).
		 * @return bool
		 */
		public static function can_manage_sections( $home_id, $user_id = 0 ) {
			$home_id          = absint( $home_id );
			$resolved_user_id = $user_id > 0 ? (int) $user_id : (int) get_current_user_id();
			if ( $resolved_user_id <= 0 || ! self::is_wiki_home( $home_id ) ) {
				return false;
			}

			$allowed = user_can( $resolved_user_id, 'edit_pages' ) && user_can( $resolved_user_id, 'edit_post', $home_id );

			/**
			 * Filter whether a user can manage section definitions for a wiki home.
			 *
			 * @param bool $allowed          Default capability result.
			 * @param int  $home_id          Wiki home page ID.
			 * @param int  $resolved_user_id User ID being evaluated.
			 */
			return (bool) apply_filters( 'wp_mem_user_can_manage_wiki_sections', $allowed, $home_id, $resolved_user_id );
		}

		/**
		 * Get the configured wiki root page ID.
		 *
		 * @return int
		 */
		public static function get_root_page_id() {
			return absint( get_option( self::OPTION_ROOT_PAGE_ID, 0 ) );
		}

		/**
		 * Find the nearest eligible home, including a nested legacy root.
		 *
		 * @param int $parent_id Starting ancestor page ID.
		 * @return int Owning wiki home ID, or 0 if none.
		 */
		public static function find_wiki_home_for_parent( $parent_id ) {
			$cursor  = absint( $parent_id );
			$visited = array();
			while ( $cursor > 0 && ! isset( $visited[ $cursor ] ) ) {
				$visited[ $cursor ] = true;
				$candidate          = get_post( $cursor );
				if ( ! $candidate instanceof WP_Post || ! self::is_eligible_page( $candidate ) ) {
					break;
				}
				if ( self::is_wiki_home( $candidate ) ) {
					return $cursor;
				}
				$cursor = (int) $candidate->post_parent;
			}
			return 0;
		}

		/**
		 * Resolve the owning wiki home ID for a member page (walking ancestors, not self).
		 *
		 * @param int $page_id Page ID.
		 * @return int Owning wiki home ID, or 0 if the page does not sit under a wiki home.
		 */
		public static function get_owning_wiki_home_id( $page_id ) {
			$post = get_post( absint( $page_id ) );
			if ( ! $post instanceof WP_Post || ! self::is_eligible_page( $post ) ) {
				return 0;
			}
			// A nested home's entry is categorized by its parent. Its children
			// use the nested home's own section definitions.
			return self::find_wiki_home_for_parent( (int) $post->post_parent );
		}

		/**
		 * A page outside a wiki uses the legacy default sections. Otherwise
		 * its section choices belong to the owning handbook.
		 *
		 * @param int $home_id Owning handbook ID, or zero for standalone pages.
		 * @param int $user_id Optional viewer user ID.
		 * @return bool
		 */
		private static function can_access_sections( $home_id, $user_id = 0 ) {
			return 0 === $home_id || self::can_read_page( $home_id, $user_id );
		}

		/**
		 * Resolve a page's effective section definition within a given wiki home.
		 *
		 * Returns null when uncategorized, when the section was removed from the handbook,
		 * or when the section originated in another handbook with a different section label.
		 *
		 * @param int        $page_id     Page ID.
		 * @param int        $home_id     Owning wiki home ID (or 0 for default fallback).
		 * @param array|null $definitions Optional preloaded definitions for $home_id.
		 * @return array{key: string, label: string, legacyCategory: ?string}|null
		 */
		public static function resolve_page_section_for_home( $page_id, $home_id = 0, ?array $definitions = null ) {
			$page_id = absint( $page_id );
			$home_id = absint( $home_id );
			$raw     = self::sanitize_category( get_post_meta( $page_id, self::META_CATEGORY, true ) );
			if ( '' === $raw ) {
				return null;
			}

			$defs    = null === $definitions ? self::get_sections_for_home( $home_id ) : $definitions;
			$matched = self::find_section_in_definitions( $raw, $defs );
			if ( null === $matched ) {
				return null;
			}

			$stored_home_id = absint( get_post_meta( $page_id, self::META_SECTION_HOME, true ) );
			if ( $stored_home_id > 0 && $home_id > 0 && $stored_home_id !== $home_id ) {
				$old_defs    = self::get_sections_for_home( $stored_home_id );
				$old_matched = self::find_section_in_definitions( $raw, $old_defs );
				if ( null === $old_matched
					|| $old_matched['key'] !== $matched['key']
					|| self::lowercase_label( $old_matched['label'] ) !== self::lowercase_label( $matched['label'] )
				) {
					return null;
				}
			}

			return $matched;
		}

		/**
		 * Collect all non-trashed descendant pages of a page, stopping at nested explicit wiki homes.
		 *
		 * @param int $root_id Starting page ID.
		 * @return WP_Post[]
		 */
		private static function collect_owned_descendants( $root_id ) {
			$root_id = absint( $root_id );
			if ( $root_id <= 0 ) {
				return array();
			}

			$all_pages = get_posts(
				array(
					'post_type'      => 'page',
					'post_status'    => array( 'publish', 'private', 'draft', 'pending', 'future' ),
					'posts_per_page' => -1,
					'no_found_rows'  => true,
				)
			);

			$children_by_parent = array();
			foreach ( $all_pages as $candidate ) {
				if ( ! $candidate instanceof WP_Post ) {
					continue;
				}
				if ( function_exists( 'wp_mem_tree_is_record' ) && wp_mem_tree_is_record( (int) $candidate->ID ) ) {
					continue;
				}
				$pid = (int) $candidate->post_parent;
				if ( ! isset( $children_by_parent[ $pid ] ) ) {
					$children_by_parent[ $pid ] = array();
				}
				$children_by_parent[ $pid ][] = $candidate;
			}

			$descendants = array();
			$visited     = array( $root_id => true );
			$queue       = array( $root_id );

			while ( ! empty( $queue ) ) {
				$current_id = array_shift( $queue );
				foreach ( $children_by_parent[ $current_id ] ?? array() as $child ) {
					$cid = (int) $child->ID;
					if ( isset( $visited[ $cid ] ) ) {
						continue;
					}
					$visited[ $cid ] = true;
					$descendants[]   = $child;
					if ( ! self::is_wiki_home( $child ) ) {
						$queue[] = $cid;
					}
				}
			}

			return $descendants;
		}

		/**
		 * Reconcile page section assignments when a page is moved between wikis with different sections.
		 *
		 * Never silently applies an unrelated section from the destination wiki and never modifies
		 * review metadata, authorship, status, or content.
		 *
		 * @param int     $post_id     Updated post ID.
		 * @param WP_Post $post_after  Post object after update.
		 * @param WP_Post $post_before Post object before update.
		 */
		public static function handle_page_moved( $post_id, $post_after, $post_before ) {
			if ( ! empty( $GLOBALS['wp_mem_restoring_backup'] ) ) {
				return;
			}
			if ( ! $post_after instanceof WP_Post || ! $post_before instanceof WP_Post || 'page' !== $post_after->post_type ) {
				return;
			}
			if ( wp_is_post_revision( $post_id ) || (int) $post_before->post_parent === (int) $post_after->post_parent ) {
				return;
			}
			if ( function_exists( 'wp_mem_tree_is_record' ) && wp_mem_tree_is_record( (int) $post_id ) ) {
				return;
			}

			$old_home_id = self::find_wiki_home_for_parent( (int) $post_before->post_parent );
			$new_home_id = self::find_wiki_home_for_parent( (int) $post_after->post_parent );
			// Moving a home can change its own assignment in the parent wiki,
			// but never the assignments of pages inside that home.
			$nodes = array( $post_after );
			if ( ! self::is_wiki_home( $post_after ) ) {
				$nodes = array_merge( $nodes, self::collect_owned_descendants( (int) $post_id ) );
			}
			foreach ( $nodes as $node ) {
				$nid     = (int) $node->ID;
				$raw_cat = self::sanitize_category( get_post_meta( $nid, self::META_CATEGORY, true ) );
				if ( '' === $raw_cat ) {
					if ( $old_home_id !== $new_home_id ) {
						delete_post_meta( $nid, self::META_SECTION_HOME );
					}
					continue;
				}

				$recorded_home_id = absint( get_post_meta( $nid, self::META_SECTION_HOME, true ) );
				$source_home_id   = $old_home_id > 0 ? $old_home_id : $recorded_home_id;

				if ( $new_home_id > 0 ) {
					if ( $source_home_id === $new_home_id ) {
						update_post_meta( $nid, self::META_SECTION_HOME, $new_home_id );
						continue;
					}

					$new_defs  = self::get_sections_for_home( $new_home_id );
					$new_match = self::find_section_in_definitions( $raw_cat, $new_defs );
					$compatible = false;

					if ( null !== $new_match ) {
						if ( $source_home_id > 0 ) {
							$old_defs   = self::get_sections_for_home( $source_home_id );
							$old_match  = self::find_section_in_definitions( $raw_cat, $old_defs );
							$compatible = (
								null !== $old_match
								&& $old_match['key'] === $new_match['key']
								&& self::lowercase_label( $old_match['label'] ) === self::lowercase_label( $new_match['label'] )
							);
						} else {
							$compatible = true;
						}
					}

					if ( $compatible ) {
						update_post_meta( $nid, self::META_SECTION_HOME, $new_home_id );
					} else {
						delete_post_meta( $nid, self::META_CATEGORY );
						delete_post_meta( $nid, self::META_SECTION_HOME );
					}
				} elseif ( $source_home_id > 0 && 0 === $recorded_home_id ) {
					// Remember origin handbook if moved outside any wiki so a subsequent move to another wiki stays safe.
					update_post_meta( $nid, self::META_SECTION_HOME, $source_home_id );
				}
			}
		}

		/**
		 * Return plain-text page title consistent with the workspace document reader.
		 *
		 * @param WP_Post $page Page post object.
		 * @return string
		 */
		private static function safe_page_title( WP_Post $page ) {
			if ( function_exists( 'wp_mem_document_safe_title' ) ) {
				return wp_mem_document_safe_title( $page );
			}
			return get_the_title( $page );
		}

		/**
		 * Format review and section metadata for a single accessible page.
		 *
		 * @param WP_Post    $page        Page object.
		 * @param array      $path        Readable ancestor titles from root to page.
		 * @param int        $user_id     Viewer user ID.
		 * @param int        $home_id     Optional owning wiki home ID.
		 * @param array|null $definitions Optional preloaded section definitions.
		 * @return array
		 */
		public static function format_page_entry( WP_Post $page, array $path, $user_id = 0, $home_id = 0, ?array $definitions = null ) {
			$resolved_home_id = $home_id > 0 ? absint( $home_id ) : self::get_owning_wiki_home_id( (int) $page->ID );
			// A page reviewer may have access to the page alone. The index
			// already passes definitions for a home it has checked.
			if ( null === $definitions && ! self::can_access_sections( $resolved_home_id, $user_id ) ) {
				$definitions = array();
			}
			$raw_category    = self::sanitize_category( get_post_meta( $page->ID, self::META_CATEGORY, true ) );
			$matched_section = self::resolve_page_section_for_home( (int) $page->ID, $resolved_home_id, $definitions );

			$wiki_category = null;
			$section_key   = null;
			$section_label = null;

			if ( null !== $matched_section ) {
				$section_key   = $matched_section['key'];
				$section_label = $matched_section['label'];
				$wiki_category = ! empty( $matched_section['legacyCategory'] ) ? $matched_section['legacyCategory'] : $matched_section['key'];
			} elseif ( 0 === $resolved_home_id && '' !== $raw_category ) {
				$fallback_match = self::find_section_in_definitions( $raw_category, self::default_sections() );
				if ( null !== $fallback_match ) {
					$section_key   = $fallback_match['key'];
					$section_label = $fallback_match['label'];
					$wiki_category = ! empty( $fallback_match['legacyCategory'] ) ? $fallback_match['legacyCategory'] : $fallback_match['key'];
				}
			}

			$review_status = self::sanitize_review_status( get_post_meta( $page->ID, self::META_REVIEW_STATUS, true ) );
			$reviewed_by   = absint( get_post_meta( $page->ID, self::META_REVIEWED_BY, true ) );
			$reviewed_at   = (string) get_post_meta( $page->ID, self::META_REVIEWED_AT, true );
			$review_note   = (string) get_post_meta( $page->ID, self::META_REVIEW_NOTE, true );
			$can_review    = self::can_review_page( $page->ID, $user_id );

			$reviewer_name = null;
			if ( $reviewed_by > 0 ) {
				$reviewer = get_userdata( $reviewed_by );
				if ( $reviewer instanceof WP_User ) {
					$reviewer_name = $reviewer->display_name;
				}
			}

			return array(
				'id'             => (int) $page->ID,
				'title'          => self::safe_page_title( $page ),
				'url'            => get_permalink( $page ),
				'editUrl'        => $can_review ? get_edit_post_link( $page->ID, 'raw' ) : null,
				'path'           => $path,
				'wikiCategory'   => $wiki_category,
				'section'        => $section_key,
				'sectionLabel'   => $section_label,
				'reviewStatus'   => '' !== $review_status ? $review_status : null,
				'reviewedBy'     => $reviewed_by > 0 ? $reviewed_by : null,
				'reviewedByName' => $reviewer_name,
				'reviewedAt'     => '' !== $reviewed_at ? $reviewed_at : null,
				'reviewNote'     => '' !== $review_note ? $review_note : null,
				'canReview'      => $can_review,
			);
		}

		/**
		 * Return wiki membership, section options, and review context for the workspace document reader
		 * without disclosing an inaccessible wiki home or its section names.
		 *
		 * @param WP_Post     $page          Readable page post.
		 * @param int         $user_id       Optional viewer user ID.
		 * @param string|null $rendered_html Content rendered for this viewer, if available.
		 * @return array<string, mixed>|null
		 */
		public static function get_page_review_context( WP_Post $page, $user_id = 0, $rendered_html = null ) {
			if ( 'page' !== $page->post_type || ! self::can_read_page( $page, $user_id ) ) {
				return null;
			}

			$resolved_user_id = $user_id > 0 ? (int) $user_id : (int) get_current_user_id();
			$is_self_home     = self::is_wiki_home( $page );
			$can_manage_home  = self::can_manage_wiki_home( (int) $page->ID, $resolved_user_id );
			$owning_home_id   = $is_self_home ? (int) $page->ID : self::get_owning_wiki_home_id( (int) $page->ID );

			$home_post     = $owning_home_id > 0 ? get_post( $owning_home_id ) : null;
			$home_readable = ( $home_post instanceof WP_Post ) && self::can_read_page( $home_post, $resolved_user_id );

			$accessible_root_id    = $home_readable ? (int) $home_post->ID : 0;
			$accessible_root_title = $home_readable ? self::safe_page_title( $home_post ) : null;
			$is_root               = $home_readable && (int) $page->ID === (int) $home_post->ID;
			$is_explicit_home      = $home_readable && self::is_explicit_home( $home_post );

			$review_status = self::sanitize_review_status( get_post_meta( $page->ID, self::META_REVIEW_STATUS, true ) );
			$raw_category  = self::sanitize_category( get_post_meta( $page->ID, self::META_CATEGORY, true ) );

			$available_sections = array();
			$matched_section    = null;

			if ( $home_readable ) {
				$defs = self::get_sections_for_home( $accessible_root_id );
				foreach ( $defs as $def ) {
					$available_sections[] = array(
						'key'   => $def['key'],
						'label' => $def['label'],
					);
				}
				if ( ! $is_root ) {
					$matched_section = self::resolve_page_section_for_home( (int) $page->ID, $accessible_root_id, $defs );
				}
			} elseif ( 0 === $owning_home_id && '' !== $raw_category ) {
				// Page outside any wiki with a legacy category still surfaces its own review metadata.
				$matched_section = self::find_section_in_definitions( $raw_category, self::default_sections() );
			}

			$under_readable_home = $home_readable && ! $is_root;
			$in_wiki             = $under_readable_home && ( $is_explicit_home || null !== $matched_section );

			if ( ! $is_root && ! $in_wiki && null === $matched_section && '' === $review_status && ! $can_manage_home ) {
				return null;
			}

			// A wiki update has no pre-rendered document. Use the same viewer-filtered
			// content as the reader, without rendering as a different user.
			if ( null === $rendered_html && $resolved_user_id === (int) get_current_user_id() && function_exists( 'wp_mem_document_render_content' ) ) {
				$rendered_html = wp_mem_document_render_content( $page );
			}
			$entry = self::format_page_entry( $page, array( self::safe_page_title( $page ) ), $resolved_user_id );

			return array(
				'isRoot'            => $is_root,
				'isHome'            => $is_root && $is_explicit_home,
				'isLegacyRoot'      => self::is_configured_root( $page ),
				'canManageHome'     => $can_manage_home,
				'hasEmbeddedIndex'  => self::has_embedded_index( $page, $rendered_html ),
				'isExplicitHome'    => $is_explicit_home,
				'inWiki'            => $in_wiki,
				'rootPageId'        => $accessible_root_id,
				'rootTitle'         => $accessible_root_title,
				'category'          => $home_readable || 0 === $owning_home_id ? $entry['wikiCategory'] : null,
				'section'           => $home_readable || 0 === $owning_home_id ? $entry['section'] : null,
				'sectionLabel'      => $home_readable || 0 === $owning_home_id ? $entry['sectionLabel'] : null,
				'availableSections' => $available_sections,
				'canManageSections' => $is_root && self::can_manage_sections( $accessible_root_id, $resolved_user_id ),
				'reviewStatus'      => $entry['reviewStatus'],
				'reviewStatusLabel' => self::format_status_label( $entry['reviewStatus'] ),
				'reviewedBy'        => $entry['reviewedBy'],
				'reviewedByName'    => $entry['reviewedByName'],
				'reviewedAt'        => $entry['reviewedAt'],
				'reviewNote'        => $entry['reviewNote'],
				'canReview'         => $entry['canReview'],
			);
		}

		/**
		 * Return an empty wiki index payload with optional readable homes list.
		 *
		 * @param array<int, array{id: int, title: string}> $homes Readable wiki homes.
		 * @return array<string, mixed>
		 */
		public static function empty_index( array $homes = array() ) {
			$configured_id = self::get_root_page_id();
			return array(
				'rootPageId'           => 0,
				'configuredRootPageId' => in_array( $configured_id, array_column( $homes, 'id' ), true ) ? $configured_id : 0,
				'rootTitle'            => null,
				'isExplicitHome'       => false,
				'includeUncategorized' => false,
				'totalPages'           => 0,
				'countsByStatus'       => array(
					'verified'     => 0,
					'needs_review' => 0,
				),
				'canManageSections'    => false,
				'sectionDefinitions'   => array(),
				'sections'             => array(
					'guides'        => array(),
					'policies'      => array(),
					'decisions'     => array(),
					'uncategorized' => array(),
				),
				'nestedHomes'          => array(),
				'homes'                => array_values( $homes ),
			);
		}

		/**
		 * Match a section/category filter value against a target section key.
		 *
		 * @param string $filter_value Normalized filter string ('all', 'uncategorized', section key, or legacy category).
		 * @param string $section_key  Candidate entry's section key ('uncategorized' or defined section key).
		 * @return bool
		 */
		public static function matches_section_filter( $filter_value, $section_key ) {
			$clean = is_string( $filter_value ) ? sanitize_key( $filter_value ) : '';
			if ( '' === $clean || 'all' === $clean ) {
				return true;
			}
			if ( self::SECTION_UNCATEGORIZED === $clean ) {
				return self::SECTION_UNCATEGORIZED === $section_key;
			}
			$mapped = self::canonical_section_key( $clean );
			return $mapped === $section_key || $clean === $section_key;
		}

		/**
		 * Build a capability-filtered wiki index under the configured or given wiki home.
		 *
		 * Applies workspace object-level read checks to the home, entries, nested homes,
		 * ancestor paths, metadata, and counts before grouping so restricted pages never leak.
		 * Opted-in explicit wiki homes (`_wp_mem_wiki_home`) automatically include readable
		 * uncategorized descendants; legacy configured roots remain curated until opted in.
		 * Nested wiki homes appear as linked entries in their parent wiki while scoping their
		 * own descendants inside their own index.
		 *
		 * @param int $root_page_id Optional wiki home page ID.
		 * @param int $user_id      Optional viewer user ID.
		 * @param array $filters      Optional section, review status and query filters.
		 * @return array
		 */
		public static function build_index( $root_page_id = 0, $user_id = 0, array $filters = array() ) {
			$resolved_user_id = $user_id > 0 ? (int) $user_id : (int) get_current_user_id();
			$readable_homes   = self::get_readable_homes( $resolved_user_id );
			$empty_index      = self::empty_index( $readable_homes );

			// Discovery puts the configured root first when readable. Viewing another
			// home or falling back to one must never change the saved setting.
			$resolved_root_id = $root_page_id > 0 ? (int) $root_page_id : (int) ( $readable_homes[0]['id'] ?? 0 );
			if ( $resolved_root_id <= 0 ) {
				return $empty_index;
			}

			$root_post = get_post( $resolved_root_id );
			if ( ! $root_post instanceof WP_Post || ! self::can_read_page( $root_post, $resolved_user_id ) ) {
				return $empty_index;
			}

			$is_explicit_home = self::is_explicit_home( $root_post );
			$definitions      = self::get_sections_for_home( $resolved_root_id );

			$sections = array();
			foreach ( $definitions as $def ) {
				$sections[ $def['key'] ] = array();
			}
			if ( $is_explicit_home ) {
				$sections[ self::SECTION_UNCATEGORIZED ] = array();
			}

			$filter_section = isset( $filters['section'] ) ? sanitize_key( (string) $filters['section'] ) : '';
			$filter_cat     = isset( $filters['category'] ) ? sanitize_key( (string) $filters['category'] ) : '';
			$active_section = '' !== $filter_section && 'all' !== $filter_section ? $filter_section : $filter_cat;
			$review_status  = isset( $filters['reviewStatus'] ) ? sanitize_key( (string) $filters['reviewStatus'] ) : 'all';
			$query          = isset( $filters['query'] ) ? trim( (string) $filters['query'] ) : '';

			$all_pages = get_posts(
				array(
					'post_type'      => 'page',
					'post_status'    => array( 'publish', 'private', 'draft', 'pending', 'future' ),
					'posts_per_page' => -1,
					'orderby'        => array(
						'menu_order' => 'ASC',
						'title'      => 'ASC',
						'ID'         => 'ASC',
					),
					'no_found_rows'  => true,
				)
			);

			$pages_by_id    = array();
			$wiki_home_ids  = array();
			$configured_id  = self::get_root_page_id();
			foreach ( $all_pages as $candidate ) {
				if ( $candidate instanceof WP_Post ) {
					$cid                 = (int) $candidate->ID;
					$pages_by_id[ $cid ] = $candidate;
					if ( self::is_explicit_home( $candidate ) || ( $configured_id > 0 && $cid === $configured_id && self::is_eligible_page( $candidate ) ) ) {
						$wiki_home_ids[ $cid ] = true;
					}
				}
			}

			$nested_homes = array();
			$counts       = array(
				'verified'     => 0,
				'needs_review' => 0,
			);
			$total        = 0;

			foreach ( $all_pages as $page ) {
				if ( ! $page instanceof WP_Post || (int) $page->ID === $resolved_root_id ) {
					continue;
				}

				if ( ! self::can_read_page( $page, $resolved_user_id ) ) {
					continue;
				}

				// Confirm nearest-wiki-home ancestry under $resolved_root_id without disclosing unreadable ancestors.
				$readable_chain = array( self::safe_page_title( $page ) );
				$visited        = array( (int) $page->ID => true );
				$parent_id      = (int) $page->post_parent;
				$reaches_root   = false;

				while ( $parent_id > 0 && ! isset( $visited[ $parent_id ] ) && isset( $pages_by_id[ $parent_id ] ) ) {
					$visited[ $parent_id ] = true;
					$ancestor              = $pages_by_id[ $parent_id ];

					if ( self::can_read_page( $ancestor, $resolved_user_id ) ) {
						$readable_chain[] = self::safe_page_title( $ancestor );
					}

					if ( $parent_id === $resolved_root_id ) {
						$reaches_root = true;
						break;
					}

					// Nested wiki homes own their own subtrees so entries do not duplicate or cross restricted home boundaries.
					if ( isset( $wiki_home_ids[ $parent_id ] ) ) {
						break;
					}

					$parent_id = (int) $ancestor->post_parent;
				}

				if ( ! $reaches_root ) {
					continue;
				}

				$readable_chain = array_reverse( $readable_chain );
				$is_nested_home = isset( $wiki_home_ids[ (int) $page->ID ] );
				if ( $is_nested_home ) {
					$nested_homes[] = array(
						'id'    => (int) $page->ID,
						'title' => self::safe_page_title( $page ),
						'url'   => get_permalink( $page ),
						'path'  => $readable_chain,
					);
				}

				$matched_section = self::resolve_page_section_for_home( (int) $page->ID, $resolved_root_id, $definitions );
				if ( null === $matched_section ) {
					if ( ! $is_explicit_home ) {
						continue;
					}
					$section_key = self::SECTION_UNCATEGORIZED;
				} else {
					$section_key = $matched_section['key'];
				}

				if ( ! self::matches_section_filter( $active_section, $section_key ) ) {
					continue;
				}

				$entry = self::format_page_entry( $page, $readable_chain, $resolved_user_id, $resolved_root_id, $definitions );

				$entry_status = $entry['reviewStatus'] ?? null;
				if ( 'verified' === $review_status && 'verified' !== $entry_status ) {
					continue;
				}
				if ( 'needs_review' === $review_status && 'needs_review' !== $entry_status ) {
					continue;
				}
				if ( 'unreviewed' === $review_status && null !== $entry_status && '' !== $entry_status ) {
					continue;
				}

				if ( '' !== $query ) {
					$haystack = implode(
						' ',
						array_filter(
							array(
								(string) ( $entry['title'] ?? '' ),
								implode( ' / ', is_array( $entry['path'] ?? null ) ? $entry['path'] : array() ),
								(string) ( $entry['reviewNote'] ?? '' ),
								(string) ( $entry['reviewedByName'] ?? '' ),
								(string) ( $entry['wikiCategory'] ?? '' ),
								(string) ( $entry['section'] ?? '' ),
								(string) ( $entry['sectionLabel'] ?? '' ),
							),
							'strlen'
						)
					);
					$matched  = function_exists( 'wp_mem_commands_stripos' )
						? false !== wp_mem_commands_stripos( $haystack, $query )
						: false !== stripos( $haystack, $query );
					if ( ! $matched ) {
						continue;
					}
				}

				if ( ! isset( $sections[ $section_key ] ) ) {
					$sections[ $section_key ] = array();
				}
				$sections[ $section_key ][] = $entry;
				++$total;

				if ( 'verified' === $entry_status || 'needs_review' === $entry_status ) {
					++$counts[ $entry_status ];
				}
			}

			$section_definitions = array();
			foreach ( $definitions as $def ) {
				$section_definitions[] = array(
					'key'            => $def['key'],
					'label'          => $def['label'],
					'count'          => count( $sections[ $def['key'] ] ?? array() ),
					'legacyCategory' => $def['legacyCategory'],
				);
			}

			return array(
				'rootPageId'           => $resolved_root_id,
				'configuredRootPageId' => $empty_index['configuredRootPageId'],
				'rootTitle'            => self::safe_page_title( $root_post ),
				'isExplicitHome'       => $is_explicit_home,
				'includeUncategorized' => $is_explicit_home,
				'canManageSections'    => self::can_manage_sections( $resolved_root_id, $resolved_user_id ),
				'sectionDefinitions'   => $section_definitions,
				'totalPages'           => $total,
				'countsByStatus'       => $counts,
				'sections'             => $sections,
				'nestedHomes'          => $nested_homes,
				'homes'                => $readable_homes,
			);
		}

		/**
		 * Change only the wiki home flag. Admin saves and redirects do not need
		 * the index response and must not run content filters or shortcodes.
		 *
		 * @param int  $page_id Page ID.
		 * @param bool $enabled True to turn into a wiki home; false to undo wiki mode.
		 * @param int  $user_id Actor user ID.
		 * @return array{post: WP_Post, changed: bool}|WP_Error
		 */
		private static function update_home_meta( $page_id, $enabled, $user_id ) {
			$post = get_post( (int) $page_id );
			if ( ! $post instanceof WP_Post || ! self::is_eligible_page( $post ) ) {
				return new WP_Error(
					'not_found',
					__( 'Eligible wiki page not found.', 'wp-mem' ),
					array( 'status' => 404 )
				);
			}

			if ( ! self::can_manage_wiki_home( $post->ID, $user_id ) ) {
				return new WP_Error(
					'forbidden',
					__( 'You are not allowed to change wiki mode for this page.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}

			$was_home = self::is_explicit_home( $post );

			if ( $enabled ) {
				if ( ! $was_home ) {
					update_post_meta( $post->ID, self::META_HOME, 1 );
				}
			} elseif ( $was_home || metadata_exists( 'post', $post->ID, self::META_HOME ) ) {
				delete_post_meta( $post->ID, self::META_HOME );
			}

			/**
			 * Fires after a page's explicit wiki home state is updated.
			 *
			 * @param int  $page_id Target page ID.
			 * @param bool $enabled Whether explicit wiki home mode is now enabled.
			 * @param int  $user_id Actor user ID.
			 */
			do_action( 'wp_mem_wiki_home_updated', (int) $post->ID, $enabled, $user_id );

			return array(
				'post'    => $post,
				'changed' => $enabled !== $was_home,
			);
		}

		/**
		 * Enable or undo explicit wiki home mode (`_wp_mem_wiki_home`) on an eligible page.
		 *
		 * Preserves the page's WordPress ID, URL, blocks, hierarchy, revisions, ownership,
		 * permissions, links, review metadata, other wiki homes, and any legacy site root.
		 * Repeating either action is safe and idempotent.
		 *
		 * @param int  $page_id Page ID.
		 * @param bool $enabled True to turn into a wiki home; false to undo wiki mode.
		 * @param int  $user_id Actor user ID (defaults to current user).
		 * @return array<string, mixed>|WP_Error
		 */
		public static function set_wiki_home( $page_id, $enabled, $user_id = 0 ) {
			$resolved_user_id = $user_id > 0 ? (int) $user_id : (int) get_current_user_id();
			$next             = (bool) $enabled;
			$update           = self::update_home_meta( $page_id, $next, $resolved_user_id );
			if ( is_wp_error( $update ) ) {
				return $update;
			}

			$post  = $update['post'];
			$homes = self::get_readable_homes( $resolved_user_id );
			$index = ( $next || self::is_configured_root( $post ) )
				? self::build_index( (int) $post->ID, $resolved_user_id )
				: self::empty_index( $homes );

			return array(
				'ok'      => true,
				'pageId'  => (int) $post->ID,
				'title'   => self::safe_page_title( $post ),
				'isHome'  => $next,
				'changed' => $update['changed'],
				'wiki'    => self::get_page_review_context( $post, $resolved_user_id ),
				'index'   => $index,
				'homes'   => $homes,
			);
		}

		/**
		 * Add, rename, or remove a custom section on a single wiki handbook.
		 *
		 * Changing one handbook leaves all other handbooks untouched. Removing a section
		 * clears only the section assignment on pages in that handbook without modifying
		 * review metadata, authorship, parent hierarchy, or publish status.
		 *
		 * @param int    $home_id Wiki home page ID.
		 * @param string $action  'add', 'rename', or 'remove'.
		 * @param array  $args    Action arguments ('label', 'section_key').
		 * @param int    $user_id Optional actor user ID.
		 * @return array|WP_Error
		 */
		public static function manage_sections( $home_id, $action, array $args = array(), $user_id = 0 ) {
			$home_id          = absint( $home_id );
			$resolved_user_id = $user_id > 0 ? (int) $user_id : (int) get_current_user_id();

			if ( $resolved_user_id <= 0 ) {
				return new WP_Error(
					'rest_not_logged_in',
					__( 'Authentication is required to manage wiki sections.', 'wp-mem' ),
					array( 'status' => 401 )
				);
			}

			$home_post = get_post( $home_id );
			if ( ! $home_post instanceof WP_Post || 'page' !== $home_post->post_type || 'trash' === $home_post->post_status ) {
				return new WP_Error(
					'not_found',
					__( 'Wiki home page not found.', 'wp-mem' ),
					array( 'status' => 404 )
				);
			}

			if ( ! user_can( $resolved_user_id, 'edit_pages' ) || ! user_can( $resolved_user_id, 'edit_post', $home_id ) ) {
				return new WP_Error(
					'forbidden',
					__( 'You are not allowed to manage sections for this wiki.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}

			if ( ! self::is_wiki_home( $home_id ) ) {
				return new WP_Error(
					'not_a_wiki_home',
					__( 'Select an active wiki home page before managing sections.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}

			if ( ! self::can_manage_sections( $home_id, $resolved_user_id ) ) {
				return new WP_Error(
					'forbidden',
					__( 'You are not allowed to manage sections for this wiki.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}

			$clean_action = sanitize_key( (string) $action );
			if ( ! in_array( $clean_action, array( 'add', 'rename', 'remove' ), true ) ) {
				return new WP_Error(
					'invalid_action',
					__( 'Section action must be add, rename, or remove.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}

			$definitions = self::get_sections_for_home( $home_id );
			$stored_list = array();
			foreach ( $definitions as $def ) {
				$stored_list[] = array(
					'key'   => $def['key'],
					'label' => $def['label'],
				);
			}

			$affected_count = 0;
			$target_section = null;

			if ( 'add' === $clean_action ) {
				if ( count( $stored_list ) >= self::MAX_SECTIONS_PER_WIKI ) {
					return new WP_Error(
						'section_limit_reached',
						__( 'This wiki has reached the maximum number of sections.', 'wp-mem' ),
						array( 'status' => 400 )
					);
				}

				$validated_label = self::validate_section_label( $args['label'] ?? '' );
				if ( is_wp_error( $validated_label ) ) {
					return $validated_label;
				}

				$lower_new = self::lowercase_label( $validated_label );
				foreach ( $stored_list as $existing ) {
					if ( self::lowercase_label( $existing['label'] ) === $lower_new ) {
						return new WP_Error(
							'duplicate_section_name',
							__( 'A section with that name already exists in this wiki.', 'wp-mem' ),
							array( 'status' => 409 )
						);
					}
				}

				$existing_keys  = array_column( $stored_list, 'key' );
				$new_key        = self::generate_section_key( $validated_label, $existing_keys );
				$target_section = array(
					'key'   => $new_key,
					'label' => $validated_label,
				);
				$stored_list[]  = $target_section;

				update_post_meta( $home_id, self::META_SECTIONS, $stored_list );
			} elseif ( 'rename' === $clean_action ) {
				$raw_key = self::sanitize_section_key( $args['section_key'] ?? ( $args['sectionKey'] ?? '' ) );
				$mapped  = self::canonical_section_key( $raw_key );

				$validated_label = self::validate_section_label( $args['label'] ?? '' );
				if ( is_wp_error( $validated_label ) ) {
					return $validated_label;
				}

				$found_idx = -1;
				foreach ( $stored_list as $idx => $existing ) {
					if ( $existing['key'] === $mapped || $existing['key'] === $raw_key ) {
						$found_idx = $idx;
						break;
					}
				}

				if ( $found_idx < 0 ) {
					return new WP_Error(
						'section_not_found',
						__( 'Section not found in this wiki.', 'wp-mem' ),
						array( 'status' => 404 )
					);
				}

				$lower_new = self::lowercase_label( $validated_label );
				foreach ( $stored_list as $idx => $existing ) {
					if ( $idx !== $found_idx && self::lowercase_label( $existing['label'] ) === $lower_new ) {
						return new WP_Error(
							'duplicate_section_name',
							__( 'A section with that name already exists in this wiki.', 'wp-mem' ),
							array( 'status' => 409 )
						);
					}
				}

				$stored_list[ $found_idx ]['label'] = $validated_label;
				$target_section                     = $stored_list[ $found_idx ];

				update_post_meta( $home_id, self::META_SECTIONS, $stored_list );
			} else {
				// Remove section.
				$raw_key = self::sanitize_section_key( $args['section_key'] ?? ( $args['sectionKey'] ?? '' ) );
				$mapped  = self::canonical_section_key( $raw_key );

				$found_idx = -1;
				foreach ( $stored_list as $idx => $existing ) {
					if ( $existing['key'] === $mapped || $existing['key'] === $raw_key ) {
						$found_idx = $idx;
						break;
					}
				}

				if ( $found_idx < 0 ) {
					return new WP_Error(
						'section_not_found',
						__( 'Section not found in this wiki.', 'wp-mem' ),
						array( 'status' => 404 )
					);
				}

				$target_section = $stored_list[ $found_idx ];
				$removed_key    = $target_section['key'];
				$legacy_alias   = self::SECTION_TO_LEGACY_CATEGORY[ $removed_key ] ?? '';

				array_splice( $stored_list, $found_idx, 1 );
				update_post_meta( $home_id, self::META_SECTIONS, array_values( $stored_list ) );

				// Clear section assignment only on pages belonging to this handbook;
				// preserve review metadata, authorship, parent hierarchy, and publish status.
				$descendants = self::collect_owned_descendants( $home_id );
				foreach ( $descendants as $child ) {
					$child_cat = self::sanitize_category( get_post_meta( $child->ID, self::META_CATEGORY, true ) );
					if ( '' === $child_cat ) {
						continue;
					}
					if ( $child_cat === $removed_key || ( '' !== $legacy_alias && $child_cat === $legacy_alias ) ) {
						if ( self::can_read_page( $child, $resolved_user_id ) ) {
							++$affected_count;
						}
						delete_post_meta( $child->ID, self::META_CATEGORY );
						delete_post_meta( $child->ID, self::META_SECTION_HOME );
					}
				}
			}

			/**
			 * Fires after a wiki handbook's section definitions have been updated.
			 *
			 * @param int    $home_id          Wiki home page ID.
			 * @param string $clean_action     'add', 'rename', or 'remove'.
			 * @param array  $target_section   Affected section {key, label}.
			 * @param int    $resolved_user_id Actor user ID.
			 */
			do_action( 'wp_mem_wiki_sections_updated', $home_id, $clean_action, $target_section, $resolved_user_id );

			$index = self::build_index( $home_id, $resolved_user_id );

			return array(
				'ok'                 => true,
				'action'             => $clean_action,
				'rootPageId'         => $home_id,
				'section'            => $target_section,
				'affectedCount'      => $affected_count,
				'sectionDefinitions' => $index['sectionDefinitions'],
				'index'              => $index,
			);
		}

		/**
		 * Assign, change, or clear a page's wiki section independently of its review status.
		 *
		 * Never counts as a verification, never reassigns authorship, and never moves,
		 * deletes, or republishes the page.
		 *
		 * @param int    $page_id      Page ID.
		 * @param string $section      Section key, legacy category alias, or empty string to clear.
		 * @param int    $user_id      Actor user ID (defaults to current user).
		 * @return array|WP_Error
		 */
		public static function set_page_section( $page_id, $section = '', $user_id = 0 ) {
			$post = get_post( (int) $page_id );
			if ( ! $post instanceof WP_Post || 'page' !== $post->post_type || 'trash' === $post->post_status ) {
				return new WP_Error(
					'not_found',
					__( 'Wiki page not found.', 'wp-mem' ),
					array( 'status' => 404 )
				);
			}

			if ( function_exists( 'wp_mem_tree_is_record' ) && wp_mem_tree_is_record( (int) $post->ID ) ) {
				return new WP_Error(
					'not_found',
					__( 'Wiki page not found.', 'wp-mem' ),
					array( 'status' => 404 )
				);
			}

			$resolved_user_id = $user_id > 0 ? (int) $user_id : (int) get_current_user_id();
			if ( ! self::can_review_page( $post->ID, $resolved_user_id ) ) {
				return new WP_Error(
					'forbidden',
					__( 'You are not allowed to update the wiki section for this page.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}

			$owning_home_id = self::get_owning_wiki_home_id( (int) $post->ID );
			if ( ! self::can_access_sections( $owning_home_id, $resolved_user_id ) ) {
				return new WP_Error( 'forbidden', __( 'You cannot change this wiki section.', 'wp-mem' ), array( 'status' => 403 ) );
			}

			$raw_input = is_string( $section ) ? trim( $section ) : '';
			$stored_key = '';

			if ( '' === $raw_input ) {
				delete_post_meta( $post->ID, self::META_CATEGORY );
				delete_post_meta( $post->ID, self::META_SECTION_HOME );
			} else {
				$definitions = self::get_sections_for_home( $owning_home_id );
				$matched     = self::find_section_in_definitions( $raw_input, $definitions );
				if ( null === $matched ) {
					return new WP_Error(
						'invalid_section',
						__( 'Selected section does not belong to this wiki.', 'wp-mem' ),
						array( 'status' => 400 )
					);
				}

				$stored_value = ! empty( $matched['legacyCategory'] ) ? $matched['legacyCategory'] : $matched['key'];
				$stored_key   = $matched['key'];
				update_post_meta( $post->ID, self::META_CATEGORY, $stored_value );
				if ( $owning_home_id > 0 ) {
					update_post_meta( $post->ID, self::META_SECTION_HOME, $owning_home_id );
				} else {
					delete_post_meta( $post->ID, self::META_SECTION_HOME );
				}
			}

			/**
			 * Fires after a wiki page's section assignment has been updated without changing review state.
			 *
			 * @param int    $page_id          Updated page ID.
			 * @param string $stored_key       New section key, or empty string when cleared.
			 * @param int    $resolved_user_id Editor who changed the section.
			 */
			do_action( 'wp_mem_wiki_page_section_updated', (int) $post->ID, $stored_key, $resolved_user_id );

			return self::format_page_entry( $post, array( self::safe_page_title( $post ) ), $resolved_user_id, $owning_home_id );
		}

		/**
		 * Persist a wiki review status change after verifying editor capability.
		 *
		 * @param int         $page_id  Page ID.
		 * @param string      $status   'verified' or 'needs_review'.
		 * @param string      $note     Optional review note.
		 * @param int         $user_id  Actor user ID (defaults to current user).
		 * @param string|null $category Optional wiki category or section update.
		 * @return array|WP_Error
		 */
		public static function set_review_status( $page_id, $status, $note = '', $user_id = 0, $category = null ) {
			$post = get_post( (int) $page_id );
			if ( ! $post instanceof WP_Post || 'page' !== $post->post_type || 'trash' === $post->post_status ) {
				return new WP_Error(
					'not_found',
					__( 'Wiki page not found.', 'wp-mem' ),
					array( 'status' => 404 )
				);
			}

			$resolved_user_id = $user_id > 0 ? (int) $user_id : get_current_user_id();
			if ( ! self::can_review_page( $post->ID, $resolved_user_id ) ) {
				return new WP_Error(
					'forbidden',
					__( 'You are not allowed to update review status for this page.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}

			$clean_status = self::sanitize_review_status( $status );
			if ( '' === $clean_status ) {
				return new WP_Error(
					'invalid_status',
					__( 'Review status must be verified or needs_review.', 'wp-mem' ),
					array( 'status' => 400 )
				);
			}

			$owning_home_id = self::get_owning_wiki_home_id( (int) $post->ID );
			$section_update = null;
			if ( null !== $category ) {
				if ( ! self::can_access_sections( $owning_home_id, $resolved_user_id ) ) {
					return new WP_Error( 'forbidden', __( 'You cannot change this wiki section.', 'wp-mem' ), array( 'status' => 403 ) );
				}
				$raw_cat = trim( (string) $category );
				if ( '' === $raw_cat ) {
					$section_update = '';
				} else {
					$definitions = self::get_sections_for_home( $owning_home_id );
					$matched     = self::find_section_in_definitions( $raw_cat, $definitions );
					if ( null === $matched ) {
						return new WP_Error(
							'invalid_section',
							__( 'Selected section does not belong to this wiki.', 'wp-mem' ),
							array( 'status' => 400 )
						);
					}
					$section_update = ! empty( $matched['legacyCategory'] ) ? $matched['legacyCategory'] : $matched['key'];
				}
			}

			$clean_note  = sanitize_textarea_field( (string) $note );
			$reviewed_at = gmdate( 'Y-m-d\TH:i:s\Z' );

			update_post_meta( $post->ID, self::META_REVIEW_STATUS, $clean_status );
			update_post_meta( $post->ID, self::META_REVIEWED_BY, $resolved_user_id );
			update_post_meta( $post->ID, self::META_REVIEWED_AT, $reviewed_at );
			update_post_meta( $post->ID, self::META_REVIEW_NOTE, $clean_note );

			if ( null !== $section_update ) {
				if ( '' === $section_update ) {
					delete_post_meta( $post->ID, self::META_CATEGORY );
					delete_post_meta( $post->ID, self::META_SECTION_HOME );
				} else {
					update_post_meta( $post->ID, self::META_CATEGORY, $section_update );
					if ( $owning_home_id > 0 ) {
						update_post_meta( $post->ID, self::META_SECTION_HOME, $owning_home_id );
					}
				}
			}

			/**
			 * Fires after a wiki page review status has been updated.
			 *
			 * @param int    $page_id          Updated page ID.
			 * @param string $clean_status     New status ('verified' or 'needs_review').
			 * @param int    $resolved_user_id Editor who performed the review.
			 * @param string $clean_note       Optional review note.
			 */
			do_action( 'wp_mem_wiki_review_status_updated', (int) $post->ID, $clean_status, $resolved_user_id, $clean_note );

			return self::format_page_entry( $post, array( self::safe_page_title( $post ) ), $resolved_user_id, $owning_home_id );
		}

		/**
		 * Register REST API endpoints for the wiki index, sections, review actions, and wiki root selection.
		 */
		public static function register_rest_routes() {
			register_rest_route(
				self::REST_NAMESPACE,
				'/wiki/index',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'rest_get_index' ),
					'permission_callback' => static function () {
						return is_user_logged_in();
					},
					'args'                => array(
						'root_page_id'  => array(
							'type'              => 'integer',
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
						'section'       => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_key',
						),
						'category'      => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_key',
						),
						'review_status' => array(
							'type'              => 'string',
							'default'           => 'all',
							'sanitize_callback' => 'sanitize_key',
						),
						'query'         => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				)
			);

			register_rest_route(
				self::REST_NAMESPACE,
				'/wiki/sections',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'rest_manage_sections' ),
					'permission_callback' => array( __CLASS__, 'rest_can_manage_sections' ),
					'args'                => array(
						'root_page_id' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'action'       => array(
							'type'              => 'string',
							'required'          => true,
							'enum'              => array( 'add', 'rename', 'remove' ),
							'sanitize_callback' => 'sanitize_key',
						),
						'label'        => array(
							'type'              => 'string',
							'required'          => false,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'section_key'  => array(
							'type'              => 'string',
							'required'          => false,
							'sanitize_callback' => 'sanitize_key',
						),
					),
				)
			);

			register_rest_route(
				self::REST_NAMESPACE,
				'/wiki/pages/(?P<id>\d+)/section',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'rest_set_page_section' ),
					'permission_callback' => array( __CLASS__, 'rest_can_review_page' ),
					'args'                => array(
						'id'           => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'section'      => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_key',
						),
						'root_page_id' => array(
							'type'              => 'integer',
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
					),
				)
			);

			register_rest_route(
				self::REST_NAMESPACE,
				'/wiki/homes',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'rest_list_homes' ),
					'permission_callback' => static function () {
						return is_user_logged_in() && current_user_can( 'read' );
					},
				)
			);

			register_rest_route(
				self::REST_NAMESPACE,
				'/wiki/pages/(?P<id>\d+)/home',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'rest_set_wiki_home' ),
					'permission_callback' => array( __CLASS__, 'rest_can_manage_wiki_home' ),
					'args'                => array(
						'id'      => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'enabled' => array(
							'type'              => 'boolean',
							'required'          => true,
							'sanitize_callback' => array( __CLASS__, 'sanitize_wiki_home' ),
						),
					),
				)
			);

			register_rest_route(
				self::REST_NAMESPACE,
				'/wiki/pages/(?P<id>\d+)/review',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'rest_set_review_status' ),
					'permission_callback' => array( __CLASS__, 'rest_can_review_page' ),
					'args'                => array(
						'id'           => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'status'       => array(
							'type'              => 'string',
							'required'          => true,
							'enum'              => self::VALID_STATUSES,
							'sanitize_callback' => array( __CLASS__, 'sanitize_review_status' ),
						),
						'note'         => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_textarea_field',
						),
						'category'     => array(
							'type'              => 'string',
							'required'          => false,
							'sanitize_callback' => array( __CLASS__, 'sanitize_category' ),
						),
						'section'      => array(
							'type'              => 'string',
							'required'          => false,
							'sanitize_callback' => array( __CLASS__, 'sanitize_category' ),
						),
						'root_page_id' => array(
							'type'              => 'integer',
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
					),
				)
			);

			register_rest_route(
				self::REST_NAMESPACE,
				'/wiki/root',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'rest_set_root' ),
					'permission_callback' => static function () {
						if ( ! is_user_logged_in() || ! current_user_can( 'edit_pages' ) ) {
							return new WP_Error(
								'forbidden',
								__( 'You are not allowed to configure the wiki root page.', 'wp-mem' ),
								array( 'status' => 403 )
							);
						}
						return true;
					},
					'args'                => array(
						'root_page_id' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
					),
				)
			);
		}

		/**
		 * REST permission callback for updating wiki review state or page section assignment.
		 *
		 * @param WP_REST_Request $request REST request.
		 * @return true|WP_Error
		 */
		public static function rest_can_review_page( WP_REST_Request $request ) {
			if ( ! is_user_logged_in() ) {
				return new WP_Error(
					'rest_not_logged_in',
					__( 'Authentication is required to update wiki page settings.', 'wp-mem' ),
					array( 'status' => 401 )
				);
			}

			$page_id = absint( $request->get_param( 'id' ) );
			if ( ! self::can_review_page( $page_id ) ) {
				return new WP_Error(
					'forbidden',
					__( 'You are not allowed to update this wiki page.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}

			return true;
		}

		/**
		 * REST permission callback for managing handbook section definitions.
		 *
		 * @param WP_REST_Request $request REST request.
		 * @return true|WP_Error
		 */
		public static function rest_can_manage_sections( WP_REST_Request $request ) {
			if ( ! is_user_logged_in() ) {
				return new WP_Error(
					'rest_not_logged_in',
					__( 'Authentication is required to manage wiki sections.', 'wp-mem' ),
					array( 'status' => 401 )
				);
			}

			$root_page_id = absint( $request->get_param( 'root_page_id' ) );
			if ( ! current_user_can( 'edit_pages' ) || $root_page_id <= 0 || ! current_user_can( 'edit_post', $root_page_id ) ) {
				return new WP_Error(
					'forbidden',
					__( 'You are not allowed to manage sections for this wiki.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}

			if ( self::is_wiki_home( $root_page_id ) && ! self::can_manage_sections( $root_page_id ) ) {
				return new WP_Error(
					'forbidden',
					__( 'You are not allowed to manage sections for this wiki.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}

			return true;
		}

		/**
		 * REST permission callback for enabling or undoing wiki home mode on a page.
		 *
		 * @param WP_REST_Request $request REST request.
		 * @return true|WP_Error
		 */
		public static function rest_can_manage_wiki_home( WP_REST_Request $request ) {
			if ( ! is_user_logged_in() ) {
				return new WP_Error(
					'rest_not_logged_in',
					__( 'Authentication is required to change wiki mode.', 'wp-mem' ),
					array( 'status' => 401 )
				);
			}

			$page_id = absint( $request->get_param( 'id' ) );
			if ( ! self::can_manage_wiki_home( $page_id ) ) {
				return new WP_Error(
					'forbidden',
					__( 'You are not allowed to change wiki mode for this page.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}

			return true;
		}

		/**
		 * REST callback: list all readable wiki homes for the current user.
		 *
		 * @return WP_REST_Response
		 */
		public static function rest_list_homes() {
			$homes = self::get_readable_homes();
			return rest_ensure_response(
				array(
					'total' => count( $homes ),
					'homes' => $homes,
				)
			);
		}

		/**
		 * REST callback: enable or undo wiki home mode on a page.
		 *
		 * @param WP_REST_Request $request REST request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function rest_set_wiki_home( WP_REST_Request $request ) {
			$page_id = absint( $request->get_param( 'id' ) );
			$enabled = self::sanitize_wiki_home( $request->get_param( 'enabled' ) );

			$result = self::set_wiki_home( $page_id, $enabled, get_current_user_id() );
			if ( is_wp_error( $result ) ) {
				return $result;
			}

			return rest_ensure_response( $result );
		}

		/**
		 * REST callback: return the capability-filtered wiki index.
		 *
		 * @param WP_REST_Request $request REST request.
		 * @return WP_REST_Response
		 */
		public static function rest_get_index( WP_REST_Request $request ) {
			$root_page_id = absint( $request->get_param( 'root_page_id' ) );
			$filters      = array(
				'section'      => (string) $request->get_param( 'section' ),
				'category'     => (string) $request->get_param( 'category' ),
				'reviewStatus' => (string) $request->get_param( 'review_status' ),
				'query'        => (string) $request->get_param( 'query' ),
			);
			return rest_ensure_response( self::build_index( $root_page_id, 0, $filters ) );
		}

		/**
		 * REST callback: add, rename, or remove custom sections for a wiki handbook.
		 *
		 * @param WP_REST_Request $request REST request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function rest_manage_sections( WP_REST_Request $request ) {
			$root_page_id = absint( $request->get_param( 'root_page_id' ) );
			$action       = (string) $request->get_param( 'action' );
			$args         = array(
				'label'       => $request->has_param( 'label' ) ? (string) $request->get_param( 'label' ) : '',
				'section_key' => $request->has_param( 'section_key' ) ? (string) $request->get_param( 'section_key' ) : '',
			);

			$result = self::manage_sections( $root_page_id, $action, $args );
			if ( is_wp_error( $result ) ) {
				return $result;
			}

			return rest_ensure_response( $result );
		}

		/**
		 * REST callback: assign, change, or clear a page's section independently of review status.
		 *
		 * @param WP_REST_Request $request REST request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function rest_set_page_section( WP_REST_Request $request ) {
			$page_id      = absint( $request->get_param( 'id' ) );
			$section      = (string) $request->get_param( 'section' );
			$root_page_id = absint( $request->get_param( 'root_page_id' ) );

			$updated = self::set_page_section( $page_id, $section, get_current_user_id() );
			if ( is_wp_error( $updated ) ) {
				return $updated;
			}

			$index_root = $root_page_id > 0 ? $root_page_id : self::get_owning_wiki_home_id( $page_id );

			return rest_ensure_response(
				array(
					'ok'    => true,
					'page'  => $updated,
					'index' => self::build_index( $index_root ),
				)
			);
		}

		/**
		 * REST callback: update a wiki page's review status and return refreshed data.
		 *
		 * @param WP_REST_Request $request REST request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function rest_set_review_status( WP_REST_Request $request ) {
			$page_id      = absint( $request->get_param( 'id' ) );
			$status       = (string) $request->get_param( 'status' );
			$note         = (string) $request->get_param( 'note' );
			$category     = null;
			if ( $request->has_param( 'section' ) ) {
				$category = (string) $request->get_param( 'section' );
			} elseif ( $request->has_param( 'category' ) ) {
				$category = (string) $request->get_param( 'category' );
			}
			$root_page_id = absint( $request->get_param( 'root_page_id' ) );

			$updated = self::set_review_status( $page_id, $status, $note, get_current_user_id(), $category );
			if ( is_wp_error( $updated ) ) {
				return $updated;
			}

			return rest_ensure_response(
				array(
					'ok'    => true,
					'page'  => $updated,
					'index' => self::build_index( $root_page_id ),
				)
			);
		}

		/**
		 * REST callback: set the team wiki root page.
		 *
		 * @param WP_REST_Request $request REST request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function rest_set_root( WP_REST_Request $request ) {
			$root_page_id = absint( $request->get_param( 'root_page_id' ) );

			if ( $root_page_id > 0 && ! self::can_read_page( $root_page_id ) ) {
				return new WP_Error(
					'forbidden',
					__( 'Selected wiki root page is not accessible.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}

			update_option( self::OPTION_ROOT_PAGE_ID, $root_page_id );

			return rest_ensure_response(
				array(
					'ok'    => true,
					'index' => self::build_index(),
				)
			);
		}

		/**
		 * Core's classic parent picker lists published pages. When the current
		 * parent is absent, default to keeping it without disclosing its ID or title.
		 *
		 * @param array   $args Dropdown arguments.
		 * @param WP_Post $post Page being edited.
		 * @return array
		 */
		public static function include_current_parent_choice( $args, $post ) {
			if ( 'page' === $post->post_type && $post->post_parent && 'publish' !== get_post_status( $post->post_parent )
				&& self::get_owning_wiki_home_id( $post->ID ) ) {
				$args['show_option_no_change'] = __( 'Keep current parent', 'wp-mem' );
			}
			return $args;
		}

		/**
		 * Resolve wp_dropdown_pages()'s no-change value before core checks for
		 * hierarchy loops. An explicit choice of no parent still clears it.
		 *
		 * @param int   $parent  Requested parent ID.
		 * @param int   $post_id Existing post ID.
		 * @param array $data    Parsed post data.
		 * @return int
		 */
		public static function resolve_current_parent_choice( $parent, $post_id, $data ) {
			if ( -1 === $parent && $post_id && 'page' === $data['post_type'] && self::get_owning_wiki_home_id( $post_id ) ) {
				return (int) wp_get_post_parent_id( $post_id );
			}
			return $parent;
		}

		/**
		 * Register the Wiki Review meta box on the Page editor screen.
		 */
		public static function register_meta_box() {
			add_meta_box(
				'wp-mem-wiki-review',
				__( 'Wiki Review Status', 'wp-mem' ),
				array( __CLASS__, 'render_meta_box' ),
				'page',
				'side',
				'default'
			);
		}

		/**
		 * Render the Wiki Review meta box on the Page edit screen.
		 *
		 * @param WP_Post $post Current page post.
		 */
		public static function render_meta_box( WP_Post $post ) {
			$owning_home_id = self::get_owning_wiki_home_id( (int) $post->ID );
			$home_readable  = self::can_access_sections( $owning_home_id );
			$definitions    = $home_readable ? self::get_sections_for_home( $owning_home_id ) : array();
			$entry          = self::format_page_entry( $post, array( self::safe_page_title( $post ) ), 0, $owning_home_id, $definitions );
			$can_review     = $entry['canReview'];
			$is_home        = self::is_explicit_home( $post );
			$can_manage_home = self::can_manage_wiki_home( (int) $post->ID );

			wp_nonce_field( 'wp_mem_wiki_meta_box', 'wp_mem_wiki_meta_box_nonce' );
			?>
			<div
				class="wp-mem-wiki-metabox"
				data-wp-mem-wiki-metabox
				data-page-id="<?php echo esc_attr( (string) $post->ID ); ?>"
				data-root-page-id="<?php echo esc_attr( (string) ( $home_readable ? $owning_home_id : 0 ) ); ?>"
			>
				<?php if ( $can_manage_home ) : ?>
					<p>
						<input type="hidden" name="wp_mem_wiki_home_present" value="1" />
						<label for="wp-mem-wiki-home">
							<input
								id="wp-mem-wiki-home"
								type="checkbox"
								name="wp_mem_wiki_home"
								value="1"
								<?php checked( $is_home ); ?>
							/>
							<strong><?php esc_html_e( 'Wiki home page', 'wp-mem' ); ?></strong>
						</label>
					</p>
					<p class="wp-mem-wiki-home-actions">
						<button
							type="button"
							class="button button-secondary"
							data-wp-mem-wiki-home-action="<?php echo esc_attr( $is_home ? 'disable' : 'enable' ); ?>"
							data-page-id="<?php echo esc_attr( (string) $post->ID ); ?>"
						>
							<?php echo esc_html( $is_home ? __( 'Undo wiki', 'wp-mem' ) : __( 'Turn into wiki', 'wp-mem' ) ); ?>
						</button>
					</p>
				<?php endif; ?>

				<?php if ( $home_readable ) : ?>
					<input type="hidden" name="wp_mem_wiki_section_home" value="<?php echo esc_attr( (string) $owning_home_id ); ?>" />
					<input type="hidden" name="wp_mem_wiki_original_category" value="<?php echo esc_attr( (string) $entry['wikiCategory'] ); ?>" />
					<p>
						<label for="wp-mem-wiki-category"><strong><?php esc_html_e( 'Wiki section', 'wp-mem' ); ?></strong></label><br />
						<select
							id="wp-mem-wiki-category"
							name="wp_mem_wiki_category"
							class="widefat"
							<?php disabled( ! $can_review ); ?>
						>
							<option value=""><?php esc_html_e( 'Uncategorized', 'wp-mem' ); ?></option>
							<?php foreach ( $definitions as $def ) : ?>
								<?php
								$option_value = ! empty( $def['legacyCategory'] ) ? $def['legacyCategory'] : $def['key'];
								$is_selected  = ( $entry['section'] === $def['key'] );
								?>
								<option value="<?php echo esc_attr( $option_value ); ?>" <?php selected( $is_selected ); ?>>
									<?php echo esc_html( $def['label'] ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</p>
				<?php endif; ?>

				<p>
					<strong><?php esc_html_e( 'Status:', 'wp-mem' ); ?></strong>
					<span data-wp-mem-wiki-status-badge>
						<?php echo esc_html( self::format_status_label( $entry['reviewStatus'] ) ); ?>
					</span>
				</p>

				<p class="description" data-wp-mem-wiki-review-meta>
					<?php
					if ( $entry['reviewedByName'] && $entry['reviewedAt'] ) {
						printf(
							/* translators: 1: reviewer name, 2: timestamp */
							esc_html__( 'Last reviewed by %1$s on %2$s', 'wp-mem' ),
							esc_html( $entry['reviewedByName'] ),
							esc_html( $entry['reviewedAt'] )
						);
					} else {
						esc_html_e( 'Not yet reviewed.', 'wp-mem' );
					}
					?>
				</p>

				<p>
					<label for="wp-mem-wiki-review-status"><strong><?php esc_html_e( 'Review status', 'wp-mem' ); ?></strong></label><br />
					<select
						id="wp-mem-wiki-review-status"
						name="wp_mem_wiki_review_status"
						class="widefat"
						<?php disabled( ! $can_review ); ?>
					>
						<option value=""><?php esc_html_e( 'Unreviewed', 'wp-mem' ); ?></option>
						<option value="verified" <?php selected( $entry['reviewStatus'], 'verified' ); ?>><?php esc_html_e( 'Verified', 'wp-mem' ); ?></option>
						<option value="needs_review" <?php selected( $entry['reviewStatus'], 'needs_review' ); ?>><?php esc_html_e( 'Needs review', 'wp-mem' ); ?></option>
					</select>
				</p>

				<p>
					<label for="wp-mem-wiki-review-note"><strong><?php esc_html_e( 'Review note', 'wp-mem' ); ?></strong></label><br />
					<textarea
						id="wp-mem-wiki-review-note"
						name="wp_mem_wiki_review_note"
						rows="3"
						class="widefat"
						<?php disabled( ! $can_review ); ?>
					><?php echo esc_textarea( (string) $entry['reviewNote'] ); ?></textarea>
				</p>

				<?php if ( $can_review ) : ?>
					<p class="wp-mem-wiki-actions">
						<button
							type="button"
							class="button button-secondary"
							data-wp-mem-wiki-action="verified"
							data-page-id="<?php echo esc_attr( (string) $post->ID ); ?>"
						>
							<?php esc_html_e( 'Mark verified', 'wp-mem' ); ?>
						</button>
						<button
							type="button"
							class="button"
							data-wp-mem-wiki-action="needs_review"
							data-page-id="<?php echo esc_attr( (string) $post->ID ); ?>"
						>
							<?php esc_html_e( 'Needs review', 'wp-mem' ); ?>
						</button>
					</p>
				<?php endif; ?>

				<p class="description" role="status" aria-live="polite" data-wp-mem-wiki-feedback></p>
			</div>
			<?php
		}

		/**
		 * Persist wiki meta box values when saving a WordPress page.
		 *
		 * @param int     $post_id Saved page ID.
		 * @param WP_Post $post    Saved page object.
		 */
		public static function save_meta_box( $post_id, $post ) {
			if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
				return;
			}

			if ( wp_is_post_revision( $post_id ) || ! $post instanceof WP_Post || 'page' !== $post->post_type ) {
				return;
			}

			$nonce = isset( $_POST['wp_mem_wiki_meta_box_nonce'] )
				? sanitize_text_field( wp_unslash( $_POST['wp_mem_wiki_meta_box_nonce'] ) )
				: '';

			if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'wp_mem_wiki_meta_box' ) ) {
				return;
			}

			if ( ! self::can_review_page( $post_id ) ) {
				return;
			}

			if ( isset( $_POST['wp_mem_wiki_home_present'] ) ) {
				$enable_home = isset( $_POST['wp_mem_wiki_home'] ) && '1' === sanitize_key( wp_unslash( $_POST['wp_mem_wiki_home'] ) );
				self::update_home_meta( $post_id, $enable_home, get_current_user_id() );
			}

			// Only submit a deliberate change in the handbook that rendered the
			// form. A concurrent change or a move may already have updated the page.
			if ( isset( $_POST['wp_mem_wiki_category'], $_POST['wp_mem_wiki_section_home'] ) ) {
				$home_id  = self::get_owning_wiki_home_id( $post_id );
				$category = sanitize_key( wp_unslash( $_POST['wp_mem_wiki_category'] ) );
				$original = isset( $_POST['wp_mem_wiki_original_category'] ) ? sanitize_key( wp_unslash( $_POST['wp_mem_wiki_original_category'] ) ) : null;
				if ( $category !== $original && $home_id === absint( wp_unslash( $_POST['wp_mem_wiki_section_home'] ) )
					&& self::can_access_sections( $home_id ) ) {
					$current = self::resolve_page_section_for_home( $post_id, $home_id );
					if ( $category !== ( $current['legacyCategory'] ?? $current['key'] ?? '' ) ) {
						self::set_page_section( $post_id, $category, get_current_user_id() );
					}
				}
			}

			$next_status = isset( $_POST['wp_mem_wiki_review_status'] )
				? self::sanitize_review_status( sanitize_key( wp_unslash( $_POST['wp_mem_wiki_review_status'] ) ) )
				: '';
			$next_note   = isset( $_POST['wp_mem_wiki_review_note'] )
				? sanitize_textarea_field( wp_unslash( $_POST['wp_mem_wiki_review_note'] ) )
				: '';

			$current_status = self::sanitize_review_status( get_post_meta( $post_id, self::META_REVIEW_STATUS, true ) );
			$current_note   = (string) get_post_meta( $post_id, self::META_REVIEW_NOTE, true );

			if ( '' === $next_status ) {
				delete_post_meta( $post_id, self::META_REVIEW_STATUS );
				delete_post_meta( $post_id, self::META_REVIEWED_BY );
				delete_post_meta( $post_id, self::META_REVIEWED_AT );
				delete_post_meta( $post_id, self::META_REVIEW_NOTE );
			} elseif ( $next_status !== $current_status || $next_note !== $current_note ) {
				self::set_review_status( $post_id, $next_status, $next_note, get_current_user_id() );
			}
		}

		/**
		 * Register the Team Wiki submenu page under Pages (readable by all signed-in users).
		 */
		public static function register_admin_page() {
			add_pages_page(
				__( 'Team Wiki', 'wp-mem' ),
				__( 'Team Wiki', 'wp-mem' ),
				'read',
				self::MENU_SLUG,
				array( __CLASS__, 'render_admin_page' )
			);
		}

		/**
		 * Enqueue the wiki feature script on the Wiki Index screen and Page editor.
		 *
		 * @param string $hook_suffix Current admin screen hook suffix.
		 */
		public static function enqueue_assets( $hook_suffix ) {
			$is_wiki_screen = 'pages_page_' . self::MENU_SLUG === $hook_suffix;
			$is_page_editor = false;

			if ( in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) ) {
				$screen         = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
				$is_page_editor = $screen && 'page' === $screen->post_type;
			}

			if ( ! $is_wiki_screen && ! $is_page_editor ) {
				return;
			}

			$base_url  = defined( 'WP_MEM_URL' ) ? WP_MEM_URL : plugin_dir_url( dirname( __DIR__ ) );
			$base_dir  = defined( 'WP_MEM_DIR' ) ? WP_MEM_DIR : plugin_dir_path( dirname( __DIR__ ) );
			$rel_path  = 'assets/features/38.js';
			$file_path = $base_dir . $rel_path;
			$version   = file_exists( $file_path ) ? (string) filemtime( $file_path ) : wp_mem_version();

			wp_enqueue_script(
				self::SCRIPT_HANDLE,
				$base_url . $rel_path,
				array(),
				$version,
				true
			);

			wp_localize_script(
				self::SCRIPT_HANDLE,
				'wpMemWikiConfig',
				array(
					'restBase'   => untrailingslashit( rest_url( self::REST_NAMESPACE . '/wiki' ) ),
					'nonce'      => wp_create_nonce( 'wp_rest' ),
					'i18n'       => array(
						'verified'        => __( 'Verified', 'wp-mem' ),
						'needsReview'     => __( 'Needs review', 'wp-mem' ),
						'unreviewed'      => __( 'Unreviewed', 'wp-mem' ),
						'markVerified'    => __( 'Mark verified', 'wp-mem' ),
						'markNeedsReview' => __( 'Needs review', 'wp-mem' ),
						'updated'         => __( 'Review status updated.', 'wp-mem' ),
						'sectionUpdated'  => __( 'Page section updated.', 'wp-mem' ),
						'sectionError'    => __( 'Could not update page section.', 'wp-mem' ),
						'sectionsUpdated' => __( 'Wiki sections updated.', 'wp-mem' ),
						'rootUpdated'     => __( 'Wiki root updated.', 'wp-mem' ),
						'homeEnabled'     => __( 'Turned into a wiki.', 'wp-mem' ),
						'homeDisabled'    => __( 'Wiki mode removed.', 'wp-mem' ),
						'turnIntoWiki'    => __( 'Turn into wiki', 'wp-mem' ),
						'undoWiki'        => __( 'Undo wiki', 'wp-mem' ),
						'forbidden'       => __( 'You do not have permission to update this page.', 'wp-mem' ),
						'error'           => __( 'Could not update wiki review status.', 'wp-mem' ),
						'emptySection'    => __( 'No accessible pages in this section.', 'wp-mem' ),
						'reviewedMeta'    => __( 'Last reviewed by %1$s on %2$s', 'wp-mem' ),
						'notReviewed'     => __( 'Not yet reviewed.', 'wp-mem' ),
						'edit'            => __( 'Edit', 'wp-mem' ),
						'reviewNote'      => __( 'Review note', 'wp-mem' ),
						'reviewNoteFor'   => __( 'for %s', 'wp-mem' ),
						'optionalNote'    => __( 'Optional note', 'wp-mem' ),
						'readOnly'        => __( 'Read only', 'wp-mem' ),
						'uncategorized'   => __( 'Uncategorized', 'wp-mem' ),
						'sectionLabel'    => __( 'Section', 'wp-mem' ),
						'sectionFor'      => __( 'Section for %s', 'wp-mem' ),
					),
				)
			);
		}

		/**
		 * Handle non-JS admin-post submission to update a page's review status.
		 */
		public static function handle_admin_post_review() {
			check_admin_referer( 'wp_mem_wiki_set_review' );

			$page_id      = isset( $_POST['page_id'] ) ? absint( wp_unslash( $_POST['page_id'] ) ) : 0;
			$status       = isset( $_POST['status'] ) ? self::sanitize_review_status( sanitize_key( wp_unslash( $_POST['status'] ) ) ) : '';
			$note         = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
			$root_page_id = isset( $_POST['root_page_id'] ) ? absint( wp_unslash( $_POST['root_page_id'] ) ) : 0;

			$result = self::set_review_status( $page_id, $status, $note );

			$redirect_args = array( 'page' => self::MENU_SLUG );
			if ( $root_page_id > 0 ) {
				$redirect_args['root_page_id'] = $root_page_id;
			}
			if ( is_wp_error( $result ) ) {
				$redirect_args['wp_mem_wiki_error'] = $result->get_error_code();
			} else {
				$redirect_args['wp_mem_wiki_updated'] = '1';
			}

			wp_safe_redirect( add_query_arg( $redirect_args, admin_url( 'edit.php?post_type=page' ) ) );
			exit;
		}

		/**
		 * Handle non-JS admin-post submission to update a page's wiki section independently of review status.
		 */
		public static function handle_admin_post_section() {
			check_admin_referer( 'wp_mem_wiki_set_section' );

			$page_id      = isset( $_POST['page_id'] ) ? absint( wp_unslash( $_POST['page_id'] ) ) : 0;
			$section      = isset( $_POST['section'] ) ? sanitize_key( wp_unslash( $_POST['section'] ) ) : '';
			$root_page_id = isset( $_POST['root_page_id'] ) ? absint( wp_unslash( $_POST['root_page_id'] ) ) : 0;

			$result = self::set_page_section( $page_id, $section, get_current_user_id() );

			$redirect_args = array(
				'post_type' => 'page',
				'page'      => self::MENU_SLUG,
			);
			if ( $root_page_id > 0 ) {
				$redirect_args['root_page_id'] = $root_page_id;
			}
			if ( is_wp_error( $result ) ) {
				$redirect_args['wp_mem_wiki_error'] = $result->get_error_code();
			} else {
				$redirect_args['wp_mem_wiki_section_updated'] = '1';
			}

			wp_safe_redirect( add_query_arg( $redirect_args, admin_url( 'edit.php' ) ) );
			exit;
		}

		/**
		 * Handle non-JS admin-post submission to add, rename, or remove wiki sections.
		 */
		public static function handle_admin_post_manage_sections() {
			check_admin_referer( 'wp_mem_wiki_manage_sections' );

			$root_page_id = isset( $_POST['root_page_id'] ) ? absint( wp_unslash( $_POST['root_page_id'] ) ) : 0;
			$action       = isset( $_POST['section_action'] ) ? sanitize_key( wp_unslash( $_POST['section_action'] ) ) : '';
			$label        = isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( $_POST['label'] ) ) : '';
			$section_key  = isset( $_POST['section_key'] ) ? sanitize_key( wp_unslash( $_POST['section_key'] ) ) : '';

			$result = self::manage_sections(
				$root_page_id,
				$action,
				array(
					'label'       => $label,
					'section_key' => $section_key,
				)
			);

			$redirect_args = array(
				'post_type' => 'page',
				'page'      => self::MENU_SLUG,
			);
			if ( $root_page_id > 0 ) {
				$redirect_args['root_page_id'] = $root_page_id;
			}
			if ( is_wp_error( $result ) ) {
				$redirect_args['wp_mem_wiki_error'] = $result->get_error_code();
			} else {
				$redirect_args['wp_mem_wiki_sections_updated'] = '1';
			}

			wp_safe_redirect( add_query_arg( $redirect_args, admin_url( 'edit.php' ) ) );
			exit;
		}

		/**
		 * Handle non-JS admin-post submission to change the configured wiki root page.
		 */
		public static function handle_admin_post_root() {
			check_admin_referer( 'wp_mem_wiki_set_root' );

			if ( ! current_user_can( 'edit_pages' ) ) {
				wp_die( esc_html__( 'You are not allowed to configure the wiki root page.', 'wp-mem' ), 403 );
			}

			$root_page_id = isset( $_POST['root_page_id'] ) ? absint( wp_unslash( $_POST['root_page_id'] ) ) : 0;
			if ( 0 === $root_page_id || self::can_read_page( $root_page_id ) ) {
				update_option( self::OPTION_ROOT_PAGE_ID, $root_page_id );
			}

			wp_safe_redirect(
				add_query_arg(
					array(
						'post_type'                => 'page',
						'page'                     => self::MENU_SLUG,
						'wp_mem_wiki_root_updated' => '1',
					),
					admin_url( 'edit.php' )
				)
			);
			exit;
		}

		/**
		 * Handle non-JS admin-post submission to enable or undo wiki home mode on a page.
		 */
		public static function handle_admin_post_home() {
			check_admin_referer( 'wp_mem_wiki_set_home' );

			$page_id = isset( $_POST['page_id'] ) ? absint( wp_unslash( $_POST['page_id'] ) ) : 0;
			$enabled = isset( $_POST['enabled'] ) && '1' === sanitize_key( wp_unslash( $_POST['enabled'] ) );

			$result = self::update_home_meta( $page_id, $enabled, get_current_user_id() );
			if ( is_wp_error( $result ) ) {
				wp_die( esc_html( $result->get_error_message() ), (int) ( $result->get_error_data()['status'] ?? 403 ) );
			}

			$redirect = get_edit_post_link( $page_id, 'raw' );
			if ( ! is_string( $redirect ) || '' === $redirect ) {
				$redirect = admin_url( 'edit.php?post_type=page&page=' . self::MENU_SLUG );
			}

			wp_safe_redirect(
				add_query_arg(
					array(
						'wp_mem_wiki_home_updated' => $enabled ? '1' : '0',
					),
					$redirect
				)
			);
			exit;
		}

		/**
		 * Render the Team Wiki admin screen.
		 */
		public static function render_admin_page() {
			$requested_root = isset( $_GET['root_page_id'] ) ? absint( wp_unslash( $_GET['root_page_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view selector.
			$index          = self::build_index( $requested_root );
			$root_page_id   = $index['configuredRootPageId'];
			$can_set_root   = current_user_can( 'edit_pages' );

			$accessible_pages = array();
			if ( $can_set_root ) {
				$candidates = get_posts(
					array(
						'post_type'      => 'page',
						'post_status'    => array( 'publish', 'private', 'draft' ),
						'posts_per_page' => -1,
						'orderby'        => 'title',
						'order'          => 'ASC',
						'no_found_rows'  => true,
					)
				);
				foreach ( $candidates as $candidate ) {
					if ( $candidate instanceof WP_Post && self::can_read_page( $candidate ) ) {
						$accessible_pages[] = $candidate;
					}
				}
			}
			?>
			<div class="wrap" data-wp-mem-wiki-index data-root-page-id="<?php echo esc_attr( (string) $index['rootPageId'] ); ?>">
				<h1><?php esc_html_e( 'Team Wiki', 'wp-mem' ); ?></h1>

				<p class="description" role="status" aria-live="polite" data-wp-mem-wiki-feedback>
					<?php
					if ( isset( $_GET['wp_mem_wiki_updated'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect notice flag.
						esc_html_e( 'Review status updated.', 'wp-mem' );
					} elseif ( isset( $_GET['wp_mem_wiki_section_updated'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect notice flag.
						esc_html_e( 'Page section updated.', 'wp-mem' );
					} elseif ( isset( $_GET['wp_mem_wiki_sections_updated'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect notice flag.
						esc_html_e( 'Wiki sections updated.', 'wp-mem' );
					} elseif ( isset( $_GET['wp_mem_wiki_root_updated'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect notice flag.
						esc_html_e( 'Wiki root updated.', 'wp-mem' );
					} elseif ( isset( $_GET['wp_mem_wiki_error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect notice flag.
						esc_html_e( 'Could not update wiki settings.', 'wp-mem' );
					}
					?>
				</p>

				<?php if ( $can_set_root ) : ?>
					<form
						method="post"
						action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
						data-wp-mem-wiki-root-form
						style="margin: 12px 0 20px;"
					>
						<input type="hidden" name="action" value="wp_mem_wiki_set_root" />
						<?php wp_nonce_field( 'wp_mem_wiki_set_root' ); ?>
						<label for="wp-mem-wiki-root-select"><strong><?php esc_html_e( 'Wiki root page:', 'wp-mem' ); ?></strong></label>
						<select id="wp-mem-wiki-root-select" name="root_page_id">
							<option value="0"><?php esc_html_e( '— Select root page —', 'wp-mem' ); ?></option>
							<?php foreach ( $accessible_pages as $candidate ) : ?>
								<option value="<?php echo esc_attr( (string) $candidate->ID ); ?>" <?php selected( $root_page_id, (int) $candidate->ID ); ?>>
									<?php echo esc_html( self::safe_page_title( $candidate ) ); ?>
								</option>
							<?php endforeach; ?>
						</select>
						<button type="submit" class="button"><?php esc_html_e( 'Save wiki root', 'wp-mem' ); ?></button>
					</form>
				<?php endif; ?>

				<?php echo self::render_index_markup( $index, true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- All dynamic values are escaped inside render_index_markup(). ?>
			</div>
			<?php
		}

		/**
		 * Render the [wp_mem_wiki_index] shortcode.
		 *
		 * @param array $atts Shortcode attributes.
		 * @return string
		 */
		public static function render_shortcode( $atts = array() ) {
			if ( ! is_user_logged_in() ) {
				return '';
			}

			$parsed  = shortcode_atts(
				array(
					'root' => 0,
				),
				is_array( $atts ) ? $atts : array(),
				'wp_mem_wiki_index'
			);
			$root_id = absint( $parsed['root'] );
			if ( 0 === $root_id ) {
				$current_post = get_post();
				if ( $current_post instanceof WP_Post && self::is_explicit_home( $current_post ) ) {
					$root_id = (int) $current_post->ID;
				}
			}

			$index = self::build_index( $root_id );

			return '<div class="wp-mem-wiki-embedded-index" data-wp-mem-wiki-embedded-index="" data-root-page-id="' . esc_attr( (string) $index['rootPageId'] ) . '">'
				. self::render_index_markup( $index, false )
				. '</div>';
		}

		/**
		 * Append the permission-filtered generated wiki index to signed-in singular views of
		 * an explicit wiki home page unless an index shortcode is already embedded.
		 *
		 * Anonymous public visitors never receive wiki markup.
		 *
		 * @param string $content Rendered page content.
		 * @return string
		 */
		public static function maybe_append_home_index_to_content( $content ) {
			if ( ! is_user_logged_in() || is_admin() || ! is_singular( 'page' ) || ! is_main_query() || ! in_the_loop() ) {
				return $content;
			}

			$post = get_post();
			if ( ! $post instanceof WP_Post || ! self::is_explicit_home( $post ) || ! self::can_read_page( $post ) ) {
				return $content;
			}

			if ( self::has_embedded_index( $post, $content ) ) {
				return $content;
			}

			$index  = self::build_index( (int) $post->ID );
			$markup = '<div class="wp-mem-wiki-embedded-index" data-wp-mem-wiki-embedded-index="" data-root-page-id="' . esc_attr( (string) $index['rootPageId'] ) . '">'
				. self::render_index_markup( $index, false )
				. '</div>';

			return '' === trim( (string) $content ) ? $markup : (string) $content . "\n" . $markup;
		}

		/**
		 * Render a section change independently of the adjacent review form.
		 *
		 * @param array $item         Editable wiki entry.
		 * @param array $definitions  Assignable sections for this handbook.
		 * @param int   $root_page_id Displayed wiki home.
		 */
		private static function render_section_form( array $item, array $definitions, $root_page_id ) {
			$select_id = 'wp-mem-wiki-section-' . $item['id'];
			$current   = (string) ( $item['section'] ?? '' );
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;">
				<input type="hidden" name="action" value="wp_mem_wiki_set_section" />
				<input type="hidden" name="page_id" value="<?php echo esc_attr( (string) $item['id'] ); ?>" />
				<input type="hidden" name="root_page_id" value="<?php echo esc_attr( (string) $root_page_id ); ?>" />
				<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'wp_mem_wiki_set_section' ) ); ?>" />
				<label class="screen-reader-text" for="<?php echo esc_attr( $select_id ); ?>">
					<?php
					/* translators: %s: Page title. */
					echo esc_html( sprintf( __( 'Section for %s', 'wp-mem' ), (string) $item['title'] ) );
					?>
				</label>
				<select
					id="<?php echo esc_attr( $select_id ); ?>"
					name="section"
					data-wp-mem-wiki-section-select
					data-page-id="<?php echo esc_attr( (string) $item['id'] ); ?>"
					data-saved-section="<?php echo esc_attr( $current ); ?>"
				>
					<option value=""><?php esc_html_e( 'Uncategorized', 'wp-mem' ); ?></option>
					<?php foreach ( $definitions as $def ) : ?>
						<option value="<?php echo esc_attr( $def['key'] ); ?>" <?php selected( $current, $def['key'] ); ?>>
							<?php echo esc_html( $def['label'] ); ?>
						</option>
					<?php endforeach; ?>
				</select>
				<button type="submit" class="button button-small hide-if-js"><?php esc_html_e( 'Save section', 'wp-mem' ); ?></button>
			</form>
			<?php
		}

		/**
		 * Render capability-filtered wiki index HTML (totals, dynamic sections, badges, and editor actions).
		 *
		 * @param array $index        Index payload from build_index().
		 * @param bool  $show_actions Whether to render editor review/section action forms.
		 * @return string
		 */
		public static function render_index_markup( array $index, $show_actions = false ) {
			$nested_homes       = $index['nestedHomes'] ?? array();
			$show_uncategorized = ! empty( $index['includeUncategorized'] ) || ! empty( $index['sections'][ self::SECTION_UNCATEGORIZED ] );
			$section_defs       = $index['sectionDefinitions'] ?? array();
			$render_sections    = $section_defs;
			if ( ! $render_sections && empty( $index['rootPageId'] ) ) {
				$render_sections = self::default_sections();
			}
			if ( $show_actions || $show_uncategorized ) {
				$render_sections[] = array(
					'key'   => self::SECTION_UNCATEGORIZED,
					'label' => __( 'Uncategorized', 'wp-mem' ),
				);
			}

			ob_start();
			?>
			<div class="wp-mem-wiki-summary" style="display:flex;gap:16px;margin-bottom:20px;">
				<span>
					<strong><?php esc_html_e( 'Total:', 'wp-mem' ); ?></strong>
					<span data-wp-mem-wiki-total><?php echo esc_html( (string) $index['totalPages'] ); ?></span>
				</span>
				<span>
					<strong><?php esc_html_e( 'Verified:', 'wp-mem' ); ?></strong>
					<span data-wp-mem-wiki-verified><?php echo esc_html( (string) $index['countsByStatus']['verified'] ); ?></span>
				</span>
				<span>
					<strong><?php esc_html_e( 'Needs review:', 'wp-mem' ); ?></strong>
					<span data-wp-mem-wiki-needs-review><?php echo esc_html( (string) $index['countsByStatus']['needs_review'] ); ?></span>
				</span>
			</div>

			<?php if ( $show_actions || $nested_homes ) : ?>
				<section class="wp-mem-wiki-nested-homes" data-wp-mem-wiki-nested-homes style="margin-bottom:20px;"<?php echo $nested_homes ? '' : ' hidden'; ?>>
					<h2><?php esc_html_e( 'Nested wikis', 'wp-mem' ); ?></h2>
					<ul>
						<?php foreach ( $nested_homes as $nested ) : ?>
							<li data-wp-mem-wiki-nested-home="<?php echo esc_attr( (string) ( $nested['id'] ?? 0 ) ); ?>">
								<a href="<?php echo esc_url( (string) ( $nested['url'] ?? '' ) ); ?>"><strong><?php echo esc_html( (string) ( $nested['title'] ?? '' ) ); ?></strong></a>
							</li>
						<?php endforeach; ?>
					</ul>
				</section>
			<?php endif; ?>

			<div data-wp-mem-wiki-sections-container>
			<?php foreach ( $render_sections as $sec ) : ?>
				<?php
				$section_key = (string) $sec['key'];
				$label       = (string) $sec['label'];
				$items       = isset( $index['sections'][ $section_key ] ) && is_array( $index['sections'][ $section_key ] )
					? $index['sections'][ $section_key ]
					: array();
				?>
				<section class="wp-mem-wiki-section" data-wp-mem-wiki-section="<?php echo esc_attr( $section_key ); ?>" style="margin-bottom:24px;"<?php echo 'uncategorized' === $section_key && ! $show_uncategorized ? ' hidden' : ''; ?>>
					<h2><?php echo esc_html( $label ); ?></h2>
					<?php if ( empty( $items ) ) : ?>
						<p class="description" data-wp-mem-wiki-empty><?php esc_html_e( 'No accessible pages in this section.', 'wp-mem' ); ?></p>
					<?php else : ?>
						<table class="widefat striped">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Page', 'wp-mem' ); ?></th>
									<th><?php esc_html_e( 'Path', 'wp-mem' ); ?></th>
									<th><?php esc_html_e( 'Review status', 'wp-mem' ); ?></th>
									<th><?php esc_html_e( 'Last reviewed', 'wp-mem' ); ?></th>
									<?php if ( $show_actions ) : ?>
										<th><?php esc_html_e( 'Actions', 'wp-mem' ); ?></th>
									<?php endif; ?>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $items as $item ) : ?>
									<tr data-wp-mem-wiki-row="<?php echo esc_attr( (string) $item['id'] ); ?>">
										<td>
											<a href="<?php echo esc_url( (string) $item['url'] ); ?>"><strong><?php echo esc_html( (string) $item['title'] ); ?></strong></a>
											<?php if ( ! empty( $item['editUrl'] ) ) : ?>
												<span> · <a href="<?php echo esc_url( (string) $item['editUrl'] ); ?>"><?php esc_html_e( 'Edit', 'wp-mem' ); ?></a></span>
											<?php endif; ?>
											<?php if ( ! empty( $item['reviewNote'] ) ) : ?>
												<div class="description"><?php echo esc_html( (string) $item['reviewNote'] ); ?></div>
											<?php endif; ?>
										</td>
										<td><?php echo esc_html( implode( ' / ', $item['path'] ) ); ?></td>
										<td>
											<span data-wp-mem-wiki-status-badge>
												<?php echo esc_html( self::format_status_label( $item['reviewStatus'] ) ); ?>
											</span>
										</td>
										<td>
											<?php
											if ( ! empty( $item['reviewedByName'] ) && ! empty( $item['reviewedAt'] ) ) {
												echo esc_html( $item['reviewedByName'] . ' · ' . $item['reviewedAt'] );
											} else {
												esc_html_e( '—', 'wp-mem' );
											}
											?>
										</td>
										<?php if ( $show_actions ) : ?>
											<td>
												<?php if ( ! empty( $item['canReview'] ) ) : ?>
													<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-flex;gap:6px;align-items:center;flex-wrap:wrap;">
														<input type="hidden" name="action" value="wp_mem_wiki_set_review" />
														<input type="hidden" name="page_id" value="<?php echo esc_attr( (string) $item['id'] ); ?>" />
														<input type="hidden" name="root_page_id" value="<?php echo esc_attr( (string) $index['rootPageId'] ); ?>" />
														<?php wp_nonce_field( 'wp_mem_wiki_set_review' ); ?>
														<label for="wp-mem-wiki-note-<?php echo esc_attr( (string) $item['id'] ); ?>"><?php
															echo esc_html__( 'Review note', 'wp-mem' ) . ' ';
															printf(
																'<span class="screen-reader-text">%s</span>',
																esc_html(
																	sprintf(
																		/* translators: %s: Page title. */
																		__( 'for %s', 'wp-mem' ),
																		(string) $item['title']
																	)
																)
															);
														?></label>
														<input
															id="wp-mem-wiki-note-<?php echo esc_attr( (string) $item['id'] ); ?>"
															type="text"
															name="note"
															value="<?php echo esc_attr( (string) $item['reviewNote'] ); ?>"
															placeholder="<?php esc_attr_e( 'Optional note', 'wp-mem' ); ?>"
															class="regular-text"
															style="max-width:160px;"
														/>
														<button
															type="submit"
															name="status"
															value="verified"
															class="button button-small"
															data-wp-mem-wiki-action="verified"
															data-page-id="<?php echo esc_attr( (string) $item['id'] ); ?>"
														>
															<?php esc_html_e( 'Mark verified', 'wp-mem' ); ?>
														</button>
														<button
															type="submit"
															name="status"
															value="needs_review"
															class="button button-small"
															data-wp-mem-wiki-action="needs_review"
															data-page-id="<?php echo esc_attr( (string) $item['id'] ); ?>"
														>
															<?php esc_html_e( 'Needs review', 'wp-mem' ); ?>
														</button>
													</form>
													<?php if ( ! empty( $section_defs ) ) : ?>
														<?php self::render_section_form( $item, $section_defs, $index['rootPageId'] ); ?>
													<?php endif; ?>
												<?php else : ?>
													<span><?php esc_html_e( 'Read only', 'wp-mem' ); ?></span>
												<?php endif; ?>
											</td>
										<?php endif; ?>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					<?php endif; ?>
				</section>
			<?php endforeach; ?>
			</div>
			<?php
			return (string) ob_get_clean();
		}

		/**
		 * Add a Wiki Review column to the Pages admin list table.
		 *
		 * @param array $columns Existing list table columns.
		 * @return array
		 */
		public static function add_pages_column( array $columns ) {
			$columns['wp_mem_wiki_review'] = __( 'Wiki Review', 'wp-mem' );
			return $columns;
		}

		/**
		 * Render the Wiki Review column for a page row.
		 *
		 * @param string $column  Column key.
		 * @param int    $post_id Page ID.
		 */
		public static function render_pages_column( $column, $post_id ) {
			if ( 'wp_mem_wiki_review' !== $column ) {
				return;
			}

			if ( ! self::can_read_page( (int) $post_id ) ) {
				echo esc_html__( '—', 'wp-mem' );
				return;
			}

			$owning_home_id = self::get_owning_wiki_home_id( (int) $post_id );
			$home_readable  = $owning_home_id > 0 && self::can_read_page( $owning_home_id );
			$matched        = $home_readable
				? self::resolve_page_section_for_home( (int) $post_id, $owning_home_id )
				: ( 0 === $owning_home_id ? self::find_section_in_definitions( get_post_meta( $post_id, self::META_CATEGORY, true ), self::default_sections() ) : null );
			$status         = self::sanitize_review_status( get_post_meta( $post_id, self::META_REVIEW_STATUS, true ) );

			if ( null === $matched && '' === $status ) {
				echo esc_html__( '—', 'wp-mem' );
				return;
			}

			$parts = array();
			if ( null !== $matched ) {
				$parts[] = $matched['label'];
			}
			if ( '' !== $status ) {
				$parts[] = self::format_status_label( $status );
			}

			echo esc_html( implode( ' · ', $parts ) );
		}

		/**
		 * Format a human-readable review status label.
		 *
		 * @param string|null $status Review status key.
		 * @return string
		 */
		private static function format_status_label( $status ) {
			if ( 'verified' === $status ) {
				return __( 'Verified', 'wp-mem' );
			}
			if ( 'needs_review' === $status ) {
				return __( 'Needs review', 'wp-mem' );
			}
			return __( 'Unreviewed', 'wp-mem' );
		}
	}

	WP_Mem_Feature_38_Wiki::init();
}
