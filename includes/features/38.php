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

require_once dirname( __DIR__ ) . '/page-owner.php';

if ( ! function_exists( 'wp_mem_lock_acquire' ) ) {
	require_once dirname( __DIR__ ) . '/locks.php';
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

		const VALID_VIEWS              = array( 'home', 'all_pages', 'owned' );
		const VALID_SORT_BY            = array( 'title', 'path', 'owner', 'section', 'reviewStatus', 'reviewer', 'reviewedAt', 'modifiedAt' );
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
			add_filter( 'rest_prepare_page', array( __CLASS__, 'filter_rest_page_meta' ), 20, 2 );
			// Discard editor snapshots before checking permissions for explicit assignments.
			add_filter( 'rest_pre_insert_page', array( __CLASS__, 'skip_unchanged_section_meta' ), 9, 2 );
			add_filter( 'rest_pre_insert_page', array( __CLASS__, 'guard_rest_page_section_meta' ), 10, 2 );
			add_filter( 'rest_pre_insert_page', array( __CLASS__, 'discard_review_snapshot' ), 11, 2 );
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
						return self::can_review_page( $post_id ) && self::can_access_page_sections( $post_id );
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
		 * Filter core page REST responses so restricted ancestors or hidden handbooks
		 * never disclose raw section keys or internal section metadata on edit requests.
		 *
		 * @param WP_REST_Response $response Page REST response.
		 * @param WP_Post          $post     Page post object.
		 * @return WP_REST_Response
		 */
		public static function filter_rest_page_meta( $response, $post ) {
			if ( ! $response instanceof WP_REST_Response || ! $post instanceof WP_Post ) {
				return $response;
			}

			$data = $response->get_data();
			if ( ! is_array( $data ) || ! isset( $data['meta'] ) || ! is_array( $data['meta'] ) ) {
				return $response;
			}

			unset( $data['meta'][ self::META_SECTION_HOME ], $data['meta'][ self::META_SECTIONS ] );
			if ( array_key_exists( self::META_CATEGORY, $data['meta'] ) && ! self::can_access_page_sections( $post ) ) {
				unset( $data['meta'][ self::META_CATEGORY ] );
			}
			$response->set_data( $data );
			return $response;
		}

		/**
		 * Reject core REST writes to _wp_mem_wiki_category when a restricted ancestor or hidden
		 * handbook blocks section visibility, before WP_REST_Meta_Fields can short-circuit equal values.
		 *
		 * @param stdClass|WP_Error $prepared_post Prepared post object for insert/update.
		 * @param WP_REST_Request   $request       REST request.
		 * @return stdClass|WP_Error
		 */
		public static function guard_rest_page_section_meta( $prepared_post, WP_REST_Request $request ) {
			if ( is_wp_error( $prepared_post ) || ! is_object( $prepared_post ) ) {
				return $prepared_post;
			}

			$meta = $request->get_param( 'meta' );
			if ( ! is_array( $meta ) || ! array_key_exists( self::META_CATEGORY, $meta ) ) {
				return $prepared_post;
			}

			$blocked = ! empty( $prepared_post->ID ) && ! self::can_access_page_sections( $prepared_post->ID );
			if ( $blocked || ( isset( $prepared_post->post_parent ) && null === self::find_wiki_home_for_parent( $prepared_post->post_parent, get_current_user_id() ) ) ) {
				return new WP_Error(
					'rest_cannot_update',
					__( 'You are not allowed to edit wiki section metadata for this page.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}

			return $prepared_post;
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

		/** A normal Gutenberg save can echo stale meta. Only the review action may write these fields. */
		public static function discard_review_snapshot( $prepared, $request ) {
			$meta = $request->get_param( 'meta' );
			if ( is_array( $meta ) ) {
				unset( $meta[ self::META_REVIEW_STATUS ], $meta[ self::META_REVIEW_NOTE ], $meta[ self::META_REVIEWED_AT ], $meta[ self::META_REVIEWED_BY ] );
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

			$home_query_args = array(
				'post_type'      => 'page',
				'post_status'    => array( 'publish', 'private', 'draft', 'pending', 'future' ),
				'meta_key'       => self::META_HOME,
				'orderby'        => array(
					'menu_order' => 'ASC',
					'title'      => 'ASC',
					'ID'         => 'ASC',
				),
				'no_found_rows'  => true,
			);

			$candidates = function_exists( 'wp_mem_workspace_posts' )
				? wp_mem_workspace_posts( $home_query_args, array( 'user_id' => $resolved_user_id ) )
				: get_posts( $home_query_args + array( 'posts_per_page' => 250 ) );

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
		 * @param int      $parent_id Starting ancestor page ID.
		 * @param int|null $user_id   Viewer ID, or null for structural operations such as moves.
		 * @return int|null Owning home ID, zero outside a wiki, or null at an unreadable ancestor.
		 */
		public static function find_wiki_home_for_parent( $parent_id, $user_id = null ) {
			$cursor  = absint( $parent_id );
			$visited = array();
			while ( $cursor > 0 && ! isset( $visited[ $cursor ] ) ) {
				$visited[ $cursor ] = true;
				$candidate          = get_post( $cursor );
				if ( ! $candidate instanceof WP_Post || ! self::is_eligible_page( $candidate ) ) {
					break;
				}
				if ( null !== $user_id && ! self::can_read_page( $candidate, $user_id ) ) {
					return null;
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
		 * A direct grant on a child does not grant access to the handbook's
		 * section metadata through a private parent. Stop at the nearest wiki.
		 *
		 * @param int|WP_Post $page    Page ID or object.
		 * @param int         $user_id Viewer, defaulting to the current user.
		 * @return bool
		 */
		private static function can_access_page_sections( $page, $user_id = 0 ) {
			$post = $page instanceof WP_Post ? $page : get_post( (int) $page );
			return $post instanceof WP_Post && null !== self::find_wiki_home_for_parent( $post->post_parent, (int) $user_id );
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
		 * Collect non-trashed descendant pages of a page, stopping at nested explicit wiki homes.
		 *
		 * Walks top-down by post_parent__in in bounded batches under WordPress so moves never
		 * perform an unbounded full-table scan.
		 *
		 * @param int $root_id Starting page ID.
		 * @return WP_Post[]
		 */
		private static function collect_owned_descendants( $root_id ) {
			$root_id = absint( $root_id );
			if ( $root_id <= 0 ) {
				return array();
			}

			$has_wpdb = isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) && ! empty( $GLOBALS['wpdb']->posts ) && ! empty( $GLOBALS['wpdb']->postmeta );
			if ( $has_wpdb && function_exists( 'wp_mem_workspace_posts_fetch_batch' ) ) {
				$posts_table    = $GLOBALS['wpdb']->posts;
				$postmeta_table = $GLOBALS['wpdb']->postmeta;
				$not_record_sql = " AND NOT EXISTS (SELECT 1 FROM {$postmeta_table} wp_mem_rec WHERE wp_mem_rec.post_id = {$posts_table}.ID AND wp_mem_rec.meta_key = '_wp_mem_db' AND (wp_mem_rec.meta_value + 0) > 0)";
				$batch_size     = defined( 'WP_MEM_WORKSPACE_POSTS_BATCH_SIZE' ) ? max( 1, min( 500, (int) WP_MEM_WORKSPACE_POSTS_BATCH_SIZE ) ) : 250;
				$descendants    = array();
				$visited        = array( $root_id => true );
				$frontier       = array( $root_id );

				while ( ! empty( $frontier ) ) {
					$next_frontier = array();
					foreach ( array_chunk( $frontier, 100 ) as $parent_chunk ) {
						$page = 1;
						do {
							$batch = wp_mem_workspace_posts_fetch_batch(
								array(
									'post_type'              => 'page',
									'post_parent__in'        => $parent_chunk,
									'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future' ),
									'posts_per_page'         => $batch_size,
									'paged'                  => $page,
									'orderby'                => array( 'ID' => 'ASC' ),
									'no_found_rows'          => true,
									'update_post_term_cache' => false,
								),
								$not_record_sql
							);
							$count = count( $batch );
							foreach ( $batch as $child ) {
								if ( ! $child instanceof WP_Post ) {
									continue;
								}
								$cid = (int) $child->ID;
								if ( isset( $visited[ $cid ] ) || ( function_exists( 'wp_mem_tree_is_record' ) && wp_mem_tree_is_record( $cid ) ) ) {
									continue;
								}
								$visited[ $cid ] = true;
								$descendants[]   = $child;
								if ( ! self::is_wiki_home( $child ) ) {
									$next_frontier[] = $cid;
								}
							}
							++$page;
						} while ( $count === $batch_size );
					}
					$frontier = $next_frontier;
				}

				return $descendants;
			}

			$all_pages = get_posts(
				array(
					'post_type'      => 'page',
					'post_status'    => array( 'publish', 'private', 'draft', 'pending', 'future' ),
					'posts_per_page' => 250,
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
		 * Format a page's UTC modified timestamp in ISO 8601 format.
		 *
		 * @param WP_Post $page Page post object.
		 * @return string|null
		 */
		private static function format_modified_at( WP_Post $page ) {
			$raw = ! empty( $page->post_modified_gmt ) && '0000-00-00 00:00:00' !== $page->post_modified_gmt
				? (string) $page->post_modified_gmt
				: (string) ( $page->post_modified ?? '' );
			if ( '' === $raw || '0000-00-00 00:00:00' === $raw ) {
				return null;
			}
			$ts = strtotime( $raw . ' UTC' );
			return false !== $ts ? gmdate( 'Y-m-d\TH:i:s\Z', $ts ) : null;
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
			if ( null === $definitions && ! self::can_access_page_sections( $page, $user_id ) ) {
				$definitions = array();
			}
			$matched_section = self::resolve_page_section_for_home( (int) $page->ID, $resolved_home_id, $definitions );
			$section_key     = $matched_section['key'] ?? null;
			$section_label   = $matched_section['label'] ?? null;
			$wiki_category   = $matched_section['legacyCategory'] ?? $section_key;

			$raw_status    = self::sanitize_review_status( get_post_meta( $page->ID, self::META_REVIEW_STATUS, true ) );
			$expiry_state  = function_exists( 'wp_mem_wiki_expiry_get_page_state' )
				? wp_mem_wiki_expiry_get_page_state( $page->ID )
				: array(
					'effectiveStatus' => '' !== $raw_status ? $raw_status : null,
					'expired'         => false,
					'statusReason'    => null,
					'expiresAt'       => null,
					'expiresAtLocal'  => null,
					'expiresAtInput'  => null,
					'siteTimezone'    => 'UTC',
				);
			$review_status = $expiry_state['effectiveStatus'];
			$reviewed_by   = absint( get_post_meta( $page->ID, self::META_REVIEWED_BY, true ) );
			$reviewed_at   = (string) get_post_meta( $page->ID, self::META_REVIEWED_AT, true );
			$review_note   = (string) get_post_meta( $page->ID, self::META_REVIEW_NOTE, true );
			$can_review    = self::can_review_page( $page->ID, $user_id );

			$owner = wp_mem_page_owner( $page );

			$reviewer_name = null;
			if ( $reviewed_by > 0 ) {
				$reviewer = get_userdata( $reviewed_by );
				if ( $reviewer instanceof WP_User ) {
					$reviewer_name = wp_strip_all_tags( (string) $reviewer->display_name );
				}
			}

			return array(
				'id'                   => (int) $page->ID,
				'title'                => self::safe_page_title( $page ),
				'url'                  => get_permalink( $page ),
				'editUrl'              => $can_review ? get_edit_post_link( $page->ID, 'raw' ) : null,
				'path'                 => $path,
				'ownerId'              => $owner['ownerId'],
				'ownerName'            => $owner['ownerName'],
				'modifiedAt'           => self::format_modified_at( $page ),
				'wikiCategory'         => $wiki_category,
				'section'              => $section_key,
				'sectionLabel'         => $section_label,
				'reviewStatus'         => $review_status,
				'reviewedBy'           => $reviewed_by > 0 ? $reviewed_by : null,
				'reviewedByName'       => $reviewer_name,
				'reviewedAt'           => '' !== $reviewed_at ? $reviewed_at : null,
				'reviewNote'           => '' !== $review_note ? $review_note : null,
				'reviewExpiresAt'      => $expiry_state['expiresAt'],
				'reviewExpiresAtLocal' => $expiry_state['expiresAtLocal'],
				'reviewExpiresAtInput' => $expiry_state['expiresAtInput'],
				'reviewExpired'        => (bool) $expiry_state['expired'],
				'reviewStatusReason'   => $expiry_state['statusReason'],
				'siteTimezone'         => (string) $expiry_state['siteTimezone'],
				'canReview'            => $can_review,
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

			$home_post       = $owning_home_id > 0 ? get_post( $owning_home_id ) : null;
			$can_see_section = self::can_access_page_sections( $page, $resolved_user_id );
			$home_readable   = ( $is_self_home || $can_see_section ) && ( $home_post instanceof WP_Post ) && self::can_read_page( $home_post, $resolved_user_id );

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
			} elseif ( $can_see_section && 0 === $owning_home_id && '' !== $raw_category ) {
				// Page outside any wiki with a legacy category still surfaces its own review metadata.
				$matched_section = self::find_section_in_definitions( $raw_category, self::default_sections() );
			}

			$under_readable_home = $home_readable && ! $is_root;
			$in_wiki             = $under_readable_home && ( $is_explicit_home || null !== $matched_section );

			// A readable, uncategorized member of a curated root still needs
			// its owner and permissions when opened from the inventory.
			if ( ! $home_readable && null === $matched_section && '' === $review_status && ! $can_manage_home ) {
				return null;
			}

			// A wiki update has no pre-rendered document. Use the same viewer-filtered
			// content as the reader, without rendering as a different user.
			if ( null === $rendered_html && $resolved_user_id === (int) get_current_user_id() && function_exists( 'wp_mem_document_render_content' ) ) {
				$rendered_html = wp_mem_document_render_content( $page );
			}
			$entry = self::format_page_entry( $page, array( self::safe_page_title( $page ) ), $resolved_user_id );

			return array(
				'isRoot'               => $is_root,
				'isHome'               => $is_root && $is_explicit_home,
				'isLegacyRoot'         => self::is_configured_root( $page ),
				'canManageHome'        => $can_manage_home,
				'hasEmbeddedIndex'     => self::has_embedded_index( $page, $rendered_html ),
				'isExplicitHome'       => $is_explicit_home,
				'inWiki'               => $in_wiki,
				'rootPageId'           => $accessible_root_id,
				'rootTitle'            => $accessible_root_title,
				'ownerId'              => $entry['ownerId'],
				'ownerName'            => $entry['ownerName'],
				'category'             => $home_readable || 0 === $owning_home_id ? $entry['wikiCategory'] : null,
				'section'              => $home_readable || 0 === $owning_home_id ? $entry['section'] : null,
				'sectionLabel'         => $home_readable || 0 === $owning_home_id ? $entry['sectionLabel'] : null,
				'availableSections'    => $available_sections,
				'canManageSections'    => $is_root && self::can_manage_sections( $accessible_root_id, $resolved_user_id ),
				'reviewStatus'         => $entry['reviewStatus'],
				'reviewStatusLabel'    => self::format_status_label( $entry['reviewStatus'] ),
				'reviewedBy'           => $entry['reviewedBy'],
				'reviewedByName'       => $entry['reviewedByName'],
				'reviewedAt'           => $entry['reviewedAt'],
				'reviewNote'           => $entry['reviewNote'],
				'reviewExpiresAt'      => $entry['reviewExpiresAt'],
				'reviewExpiresAtLocal' => $entry['reviewExpiresAtLocal'],
				'reviewExpiresAtInput' => $entry['reviewExpiresAtInput'],
				'reviewExpired'        => $entry['reviewExpired'],
				'reviewStatusReason'   => $entry['reviewStatusReason'],
				'siteTimezone'         => $entry['siteTimezone'],
				'canReview'            => $entry['canReview'],
			);
		}

		/**
		 * Sanitize requested wiki view identifier.
		 *
		 * @param mixed $value Raw view value.
		 * @return string
		 */
		public static function sanitize_view( $value ) {
			$view = is_string( $value ) ? sanitize_key( $value ) : '';
			return in_array( $view, self::VALID_VIEWS, true ) ? $view : '';
		}

		/**
		 * Sanitize requested sort field identifier.
		 *
		 * @param mixed $value Raw sort field.
		 * @return string
		 */
		public static function sanitize_sort_by( $value ) {
			if ( ! is_string( $value ) ) {
				return '';
			}
			$clean = trim( $value );
			return in_array( $clean, self::VALID_SORT_BY, true ) ? $clean : '';
		}

		/**
		 * Sanitize requested sort direction.
		 *
		 * @param mixed $value Raw direction.
		 * @return string
		 */
		public static function sanitize_sort_direction( $value ) {
			$dir = is_string( $value ) ? strtolower( trim( $value ) ) : '';
			return 'desc' === $dir ? 'desc' : 'asc';
		}

		/**
		 * Case-insensitive substring check using mbstring when available.
		 *
		 * @param string $haystack Text to search.
		 * @param string $needle   Query string.
		 * @return bool
		 */
		private static function matches_query( $haystack, $needle ) {
			if ( '' === $needle ) {
				return true;
			}
			if ( function_exists( 'mb_stripos' ) ) {
				return false !== mb_stripos( $haystack, $needle, 0, 'UTF-8' );
			}
			return false !== stripos( $haystack, $needle );
		}

		/**
		 * Compare two wiki entries deterministically for inventory sorting.
		 *
		 * @param array  $a         First entry.
		 * @param array  $b         Second entry.
		 * @param string $sort_by   Sort key.
		 * @param string $direction 'asc' or 'desc'.
		 * @return int
		 */
		private static function compare_entries( array $a, array $b, $sort_by, $direction ) {
			$dir = 'desc' === $direction ? -1 : 1;

			if ( 'reviewedAt' === $sort_by || 'modifiedAt' === $sort_by ) {
				$va = (string) ( $a[ $sort_by ] ?? '' );
				$vb = (string) ( $b[ $sort_by ] ?? '' );
				if ( $va !== $vb ) {
					if ( '' === $va ) {
						return 1;
					}
					if ( '' === $vb ) {
						return -1;
					}
					return strcmp( $va, $vb ) * $dir;
				}
			} elseif ( 'reviewStatus' === $sort_by ) {
				$order = array(
					'needs_review' => 0,
					''             => 1,
					'verified'     => 2,
				);
				$ra    = $order[ (string) ( $a['reviewStatus'] ?? '' ) ] ?? 1;
				$rb    = $order[ (string) ( $b['reviewStatus'] ?? '' ) ] ?? 1;
				if ( $ra !== $rb ) {
					return ( $ra <=> $rb ) * $dir;
				}
			} elseif ( 'owner' === $sort_by ) {
				$va = (string) ( $a['ownerName'] ?? '' );
				$vb = (string) ( $b['ownerName'] ?? '' );
				if ( '' !== $va || '' !== $vb ) {
					if ( '' === $va ) {
						return 1;
					}
					if ( '' === $vb ) {
						return -1;
					}
					$cmp = strcasecmp( $va, $vb );
					if ( 0 !== $cmp ) {
						return $cmp * $dir;
					}
				}
			} elseif ( 'reviewer' === $sort_by ) {
				$va = (string) ( $a['reviewedByName'] ?? '' );
				$vb = (string) ( $b['reviewedByName'] ?? '' );
				if ( '' !== $va || '' !== $vb ) {
					if ( '' === $va ) {
						return 1;
					}
					if ( '' === $vb ) {
						return -1;
					}
					$cmp = strcasecmp( $va, $vb );
					if ( 0 !== $cmp ) {
						return $cmp * $dir;
					}
				}
			} elseif ( 'section' === $sort_by ) {
				$cmp = strcasecmp( (string) ( $a['sectionLabel'] ?? '' ), (string) ( $b['sectionLabel'] ?? '' ) );
				if ( 0 !== $cmp ) {
					return $cmp * $dir;
				}
			} elseif ( 'path' === $sort_by ) {
				$pa  = is_array( $a['path'] ?? null ) ? implode( ' / ', $a['path'] ) : '';
				$pb  = is_array( $b['path'] ?? null ) ? implode( ' / ', $b['path'] ) : '';
				$cmp = strcasecmp( $pa, $pb );
				if ( 0 !== $cmp ) {
					return $cmp * $dir;
				}
			} elseif ( 'title' === $sort_by ) {
				$cmp = strcasecmp( (string) ( $a['title'] ?? '' ), (string) ( $b['title'] ?? '' ) );
				if ( 0 !== $cmp ) {
					return $cmp * $dir;
				}
			}

			// Deterministic tie-breaker: title ASC, then ID ASC.
			$title_cmp = strcasecmp( (string) ( $a['title'] ?? '' ), (string) ( $b['title'] ?? '' ) );
			if ( 0 !== $title_cmp ) {
				return $title_cmp;
			}
			return ( (int) ( $a['id'] ?? 0 ) ) <=> ( (int) ( $b['id'] ?? 0 ) );
		}

		/**
		 * Return an empty wiki index payload with optional readable homes list.
		 *
		 * @param array<int, array{id: int, title: string}> $homes Readable wiki homes.
		 * @param string $view Requested wiki view.
		 * @param int $per_page Requested inventory page size.
		 * @param int $user_id Viewer for the supplied readable homes.
		 * @return array<string, mixed>
		 */
		public static function empty_index( array $homes = array(), $view = 'home', $per_page = 20, $user_id = 0 ) {
			$configured_id = self::get_root_page_id();
			return array(
				'rootPageId'           => 0,
				'configuredRootPageId' => in_array( $configured_id, array_column( $homes, 'id' ), true ) ? $configured_id : 0,
				'rootTitle'            => null,
				'isExplicitHome'       => false,
				'isWikiHome'           => false,
				'view'                 => $view,
				'unreviewedCount'      => 0,
				'availableSections'    => array(),
				'owners'               => array(),
				'items'                => array(),
				'pagination'           => array(
					'page'       => 1,
					'perPage'    => $per_page,
					'totalItems' => 0,
					'totalPages' => 1,
					'hasMore'    => false,
				),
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
				'wikiHomes'            => function_exists( 'wp_mem_tree_resolve_wiki_homes' ) ? wp_mem_tree_resolve_wiki_homes( $user_id, null, $homes ) : array(),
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
		 * Check whether a page's ancestor chain reaches $root_id without crossing a nested wiki home.
		 *
		 * Matches build_index() ancestry rules for both wiki homes and arbitrary readable roots.
		 *
		 * @param WP_Post $page    Candidate page post.
		 * @param int     $root_id Requested index root page ID.
		 * @return bool
		 */
		private static function page_reaches_index_root( WP_Post $page, $root_id ) {
			$root_id = absint( $root_id );
			$cursor  = (int) $page->post_parent;
			$visited = array( (int) $page->ID => true );
			while ( $cursor > 0 && ! isset( $visited[ $cursor ] ) ) {
				$visited[ $cursor ] = true;
				if ( $cursor === $root_id ) {
					return true;
				}
				$ancestor = get_post( $cursor );
				if ( ! $ancestor instanceof WP_Post || ! self::is_eligible_page( $ancestor ) || self::is_wiki_home( $ancestor ) ) {
					return false;
				}
				$cursor = (int) $ancestor->post_parent;
			}
			return false;
		}

		/**
		 * Collect bounded candidate member pages for a wiki index.
		 *
		 * Walks top-down from $root_id using visibility-narrowed post_parent__in batches so
		 * unrelated or unreadable pages across the site are never scanned. In Home view, also
		 * checks directly shared pages and rare readable pages nested under non-public folders.
		 *
		 * @param int  $root_id   Wiki root/home page ID.
		 * @param int  $user_id   Viewer user ID (0 when logged out).
		 * @param bool $inventory True for inventory views requiring a readable ancestor chain.
		 * @return array<int, int|WP_Post>
		 */
		private static function collect_index_candidate_pages( $root_id, $user_id, $inventory ) {
			$root_id  = absint( $root_id );
			$user_id  = (int) $user_id;
			$has_wpdb = isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) && ! empty( $GLOBALS['wpdb']->posts );

			if ( ! $has_wpdb || ! function_exists( 'wp_mem_workspace_posts' ) ) {
				$fallback_args = array(
					'post_type'      => 'page',
					'post_status'    => array( 'publish', 'private', 'draft', 'pending', 'future' ),
					'posts_per_page' => 250,
					'orderby'        => array(
						'menu_order' => 'ASC',
						'title'      => 'ASC',
						'ID'         => 'ASC',
					),
					'no_found_rows'  => true,
				);
				return get_posts( $fallback_args );
			}

			$batch_size  = defined( 'WP_MEM_WORKSPACE_POSTS_BATCH_SIZE' ) ? (int) WP_MEM_WORKSPACE_POSTS_BATCH_SIZE : 250;
			$max_batches = defined( 'WP_MEM_WORKSPACE_POSTS_MAX_BATCHES' ) ? (int) WP_MEM_WORKSPACE_POSTS_MAX_BATCHES : 20;
			if ( function_exists( 'apply_filters' ) ) {
				$batch_size  = (int) apply_filters( 'wp_mem_workspace_posts_batch_size', $batch_size, array( 'post_type' => 'page' ), array( 'user_id' => $user_id ) );
				$max_batches = (int) apply_filters( 'wp_mem_workspace_posts_max_batches', $max_batches, array( 'post_type' => 'page' ), array( 'user_id' => $user_id ) );
			}
			$total_budget    = max( 1, min( 500, $batch_size ) ) * max( 1, $max_batches );
			$remaining       = $total_budget;
			$collected       = array();
			$visited_parents = array( $root_id => true );
			$posts_table     = $GLOBALS['wpdb']->posts;
			$postmeta_table  = $GLOBALS['wpdb']->postmeta;
			$not_record_sql  = " AND NOT EXISTS (SELECT 1 FROM {$postmeta_table} wp_mem_rec WHERE wp_mem_rec.post_id = {$posts_table}.ID AND wp_mem_rec.meta_key = '_wp_mem_db' AND (wp_mem_rec.meta_value + 0) > 0)";

			$expand_frontier = static function ( array $start_frontier, int &$budget ) use ( $root_id, $user_id, $not_record_sql, &$collected, &$visited_parents ) {
				$frontier = $start_frontier;
				while ( ! empty( $frontier ) && $budget > 0 ) {
					$next_frontier = array();
					foreach ( array_chunk( $frontier, 100 ) as $parent_chunk ) {
						if ( $budget <= 0 ) {
							break;
						}
						$batch = wp_mem_workspace_posts(
							array(
								'post_type'              => 'page',
								'post_parent__in'        => $parent_chunk,
								'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future' ),
								'orderby'                => array(
									'menu_order' => 'ASC',
									'title'      => 'ASC',
									'ID'         => 'ASC',
								),
								'no_found_rows'          => true,
								'update_post_term_cache' => false,
							),
							array(
								'user_id'     => $user_id,
								'extra_where' => $not_record_sql,
								'max_rows'    => $budget,
							)
						);
						foreach ( $batch as $candidate ) {
							if ( ! $candidate instanceof WP_Post ) {
								continue;
							}
							--$budget;
							$cid = (int) $candidate->ID;
							if ( $cid === $root_id || isset( $collected[ $cid ] ) ) {
								if ( $budget <= 0 ) {
									break;
								}
								continue;
							}
							if ( function_exists( 'wp_mem_tree_is_record' ) && wp_mem_tree_is_record( $cid ) ) {
								if ( $budget <= 0 ) {
									break;
								}
								continue;
							}
							$collected[ $cid ] = $candidate;

							if ( self::can_read_page( $candidate, $user_id ) && ! self::is_wiki_home( $candidate ) && ! isset( $visited_parents[ $cid ] ) ) {
								$visited_parents[ $cid ] = true;
								$next_frontier[]         = $cid;
							}
							if ( $budget <= 0 ) {
								break;
							}
						}
					}
					$frontier = $next_frontier;
				}
			};

			// Walk readable descendants from the wiki root using the handbook subtree budget.
			$expand_frontier( array( $root_id ), $remaining );

			// Home view also inspects directly shared pages under its own bounded budget so
			// neither a large handbook nor unrelated/stale shared grants can starve the other.
			// When the shared-pages index exceeds the chunked lookup cap, fall back to a
			// bounded scan restricted to non-root pages that actually hold sharing grants.
			if ( ! $inventory && $user_id > 0 && function_exists( 'wp_mem_workspace_user_shared_ids' ) ) {
				$shared_remaining = $total_budget;
				$shared_frontier  = array();
				$shared_truncated = false;
				$raw_shared_ids   = wp_mem_workspace_user_shared_ids( $user_id, $total_budget, $shared_truncated );

				$consume_shared_candidates = static function ( $batch ) use ( $root_id, $user_id, &$shared_remaining, &$collected, &$visited_parents, &$shared_frontier ) {
					foreach ( $batch as $candidate ) {
						if ( ! $candidate instanceof WP_Post ) {
							continue;
						}
						--$shared_remaining;
						$cid = (int) $candidate->ID;
						if ( $cid === $root_id || isset( $collected[ $cid ] ) ) {
							if ( $shared_remaining <= 0 ) {
								break;
							}
							continue;
						}
						if ( function_exists( 'wp_mem_tree_is_record' ) && wp_mem_tree_is_record( $cid ) ) {
							if ( $shared_remaining <= 0 ) {
								break;
							}
							continue;
						}
						if ( ! self::can_read_page( $candidate, $user_id ) || ! self::page_reaches_index_root( $candidate, $root_id ) ) {
							if ( $shared_remaining <= 0 ) {
								break;
							}
							continue;
						}
						$collected[ $cid ] = $candidate;
						if ( ! self::is_wiki_home( $candidate ) && ! isset( $visited_parents[ $cid ] ) ) {
							$visited_parents[ $cid ] = true;
							$shared_frontier[]       = $cid;
						}
						if ( $shared_remaining <= 0 ) {
							break;
						}
					}
				};

				if ( $shared_truncated ) {
					$granted_pages_where = " AND {$posts_table}.post_parent > 0{$not_record_sql} AND EXISTS (SELECT 1 FROM {$postmeta_table} wp_mem_sg WHERE wp_mem_sg.post_id = {$posts_table}.ID AND wp_mem_sg.meta_key = '_wp_mem_sharing_grants')";
					$fallback_batch      = wp_mem_workspace_posts(
						array(
							'post_type'              => 'page',
							'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future' ),
							'orderby'                => array(
								'menu_order' => 'ASC',
								'title'      => 'ASC',
								'ID'         => 'ASC',
							),
							'no_found_rows'          => true,
							'update_post_term_cache' => false,
						),
						array(
							'scope_for_user' => false,
							'extra_where'    => $granted_pages_where,
							'max_rows'       => $shared_remaining,
						)
					);
					$consume_shared_candidates( $fallback_batch );
				} else {
					$shared_ids = array_values(
						array_diff(
							$raw_shared_ids,
							array_keys( $collected ),
							array( $root_id )
						)
					);
					foreach ( array_chunk( $shared_ids, 100 ) as $id_chunk ) {
						if ( $shared_remaining <= 0 ) {
							break;
						}
						$shared_batch = wp_mem_workspace_posts(
							array(
								'post_type'              => 'page',
								'post__in'               => $id_chunk,
								'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future' ),
								'orderby'                => array(
									'menu_order' => 'ASC',
									'title'      => 'ASC',
									'ID'         => 'ASC',
								),
								'no_found_rows'          => true,
								'update_post_term_cache' => false,
							),
							array(
								'scope_for_user' => false,
								'extra_where'    => " AND {$posts_table}.post_parent > 0{$not_record_sql}",
								'max_rows'       => $shared_remaining,
							)
						);
						$consume_shared_candidates( $shared_batch );
					}
				}
				if ( ! empty( $shared_frontier ) && $shared_remaining > 0 ) {
					$expand_frontier( $shared_frontier, $shared_remaining );
				}
			}

			// Home view may also link public/internal pages nested beneath an unreadable folder
			// (along with any readable descendants below those pages) using its own bounded budget.
			if ( ! $inventory ) {
				$is_scoped_guest = $user_id > 0 && function_exists( 'wp_mem_guest_is_scoped_guest' ) && wp_mem_guest_is_scoped_guest( $user_id );
				if ( ! $is_scoped_guest ) {
					$cross_remaining = $total_budget;
					$cross_vis_where = " AND {$posts_table}.post_parent > 0{$not_record_sql} AND EXISTS (SELECT 1 FROM {$posts_table} wp_mem_par WHERE wp_mem_par.ID = {$posts_table}.post_parent AND wp_mem_par.post_type = 'page' AND (wp_mem_par.post_status <> 'publish' OR wp_mem_par.post_password <> ''))";
					$cross_batch     = wp_mem_workspace_posts(
						array(
							'post_type'              => 'page',
							'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future' ),
							'orderby'                => array(
								'menu_order' => 'ASC',
								'title'      => 'ASC',
								'ID'         => 'ASC',
							),
							'no_found_rows'          => true,
							'update_post_term_cache' => false,
						),
						array(
							'user_id'     => $user_id,
							'extra_where' => $cross_vis_where,
							'max_rows'    => $cross_remaining,
						)
					);
					$cross_frontier = array();
					foreach ( $cross_batch as $candidate ) {
						if ( ! $candidate instanceof WP_Post ) {
							continue;
						}
						--$cross_remaining;
						$cid = (int) $candidate->ID;
						if ( $cid === $root_id || isset( $collected[ $cid ] ) ) {
							if ( $cross_remaining <= 0 ) {
								break;
							}
							continue;
						}
						if ( function_exists( 'wp_mem_tree_is_record' ) && wp_mem_tree_is_record( $cid ) ) {
							if ( $cross_remaining <= 0 ) {
								break;
							}
							continue;
						}
						if ( ! self::can_read_page( $candidate, $user_id ) || ! self::page_reaches_index_root( $candidate, $root_id ) ) {
							if ( $cross_remaining <= 0 ) {
								break;
							}
							continue;
						}
						$collected[ $cid ] = $candidate;
						if ( ! self::is_wiki_home( $candidate ) && ! isset( $visited_parents[ $cid ] ) ) {
							$visited_parents[ $cid ] = true;
							$cross_frontier[]        = $cid;
						}
						if ( $cross_remaining <= 0 ) {
							break;
						}
					}
					if ( ! empty( $cross_frontier ) && $cross_remaining > 0 ) {
						$expand_frontier( $cross_frontier, $cross_remaining );
					}
				}
			}

			$pages = array_values( $collected );
			usort(
				$pages,
				static function ( WP_Post $a, WP_Post $b ) {
					if ( (int) $a->menu_order !== (int) $b->menu_order ) {
						return (int) $a->menu_order <=> (int) $b->menu_order;
					}
					$title_cmp = strcasecmp( (string) $a->post_title, (string) $b->post_title );
					if ( 0 !== $title_cmp ) {
						return $title_cmp;
					}
					return (int) $a->ID <=> (int) $b->ID;
				}
			);

			return $pages;
		}

		/**
		 * Build a capability-filtered wiki index and inventory under the configured or given root page.
		 *
		 * Applies workspace object-level read checks to the root, entries, nested homes, ancestor paths,
		 * owner choices, section choices, counts, and pagination before slicing so restricted
		 * or revoked pages never leak (#38, #492, #497, #498).
		 *
		 * @param int   $root_page_id Optional wiki root page ID.
		 * @param int   $user_id      Optional viewer user ID.
		 * @param array $options      Optional query filters, view, sorting, and pagination options.
		 * @return array
		 */
		public static function build_index( $root_page_id = 0, $user_id = 0, array $options = array() ) {
			$resolved_user_id = $user_id > 0 ? (int) $user_id : (int) get_current_user_id();
			$homes            = self::get_readable_homes( $resolved_user_id );
			$configured_root  = self::get_root_page_id();

			// Explicit rootPageId requests stay strictly scoped (never falling back to another home).
			// Default requests prefer the configured root when readable and otherwise fall back to the first readable home.
			$resolved_root_id = $root_page_id > 0 ? (int) $root_page_id : (int) ( $homes[0]['id'] ?? 0 );

			$view                 = self::sanitize_view( $options['view'] ?? '' );
			$effective_view       = '' !== $view ? $view : 'home';
			$owned_by_me          = ! empty( $options['ownedByMe'] ) || ! empty( $options['owned_by_me'] ) || 'owned' === $view;
			$owner_id             = isset( $options['ownerId'] ) ? absint( $options['ownerId'] ) : absint( $options['owner'] ?? 0 );
			$query                = isset( $options['query'] )
				? trim( (string) $options['query'] )
				: trim( (string) ( $options['search'] ?? '' ) );
			$section_raw          = ! empty( $options['section'] ) && 'all' !== $options['section']
				? (string) $options['section']
				: (string) ( $options['category'] ?? '' );
			$review_status_raw    = isset( $options['reviewStatus'] )
				? sanitize_key( (string) $options['reviewStatus'] )
				: sanitize_key( (string) ( $options['review_status'] ?? '' ) );
			$review_status_filter = in_array( $review_status_raw, array( 'verified', 'needs_review', 'unreviewed' ), true )
				? $review_status_raw
				: '';
			$sort_by              = self::sanitize_sort_by( $options['sortBy'] ?? ( $options['sort_by'] ?? '' ) );
			$sort_dir             = self::sanitize_sort_direction( $options['sortDirection'] ?? ( $options['sort_direction'] ?? 'asc' ) );
			$raw_per_page         = isset( $options['perPage'] )
				? (int) $options['perPage']
				: ( isset( $options['per_page'] ) ? (int) $options['per_page'] : 20 );
			$per_page             = max( 1, min( 100, $raw_per_page > 0 ? $raw_per_page : 20 ) );
			$raw_page             = isset( $options['page'] ) ? (int) $options['page'] : 1;
			$requested_page       = max( 1, $raw_page );

			$root_post = $resolved_root_id > 0 ? get_post( $resolved_root_id ) : null;
			if ( ! $root_post instanceof WP_Post || ! self::can_read_page( $root_post, $resolved_user_id ) ) {
				return self::empty_index( $homes, $effective_view, $per_page, $resolved_user_id );
			}

			$definitions           = self::get_sections_for_home( $resolved_root_id );
			$section_filter        = self::canonical_section_key( $section_raw );
			$is_wiki_home          = self::is_explicit_home( $root_post );
			$include_uncategorized = $is_wiki_home
				|| 'all_pages' === $view
				|| 'owned' === $view
				|| ! empty( $options['includeUncategorized'] )
				|| ! empty( $options['include_uncategorized'] )
				|| self::SECTION_UNCATEGORIZED === $section_filter
				|| $owned_by_me
				|| $owner_id > 0;

			$section_labels = array();
			foreach ( $definitions as $def ) {
				$section_labels[ $def['key'] ] = $def['label'];
			}
			if ( $include_uncategorized ) {
				$section_labels[ self::SECTION_UNCATEGORIZED ] = __( 'Uncategorized', 'wp-mem' );
			}

			// Home can link to a directly shared page without exposing a private
			// parent. Inventory rows and their owner choices require a readable path.
			$inventory = 'home' !== $effective_view || $owned_by_me || $owner_id > 0;
			$all_pages = self::collect_index_candidate_pages( $resolved_root_id, $resolved_user_id, $inventory );

			$pages_by_id   = array( $resolved_root_id => $root_post );
			$wiki_home_ids = array( $resolved_root_id => true );
			foreach ( $all_pages as $candidate ) {
				if ( $candidate instanceof WP_Post ) {
					$cid                 = (int) $candidate->ID;
					$pages_by_id[ $cid ] = $candidate;
					if ( self::is_explicit_home( $candidate ) || ( $configured_root > 0 && $cid === $configured_root && self::is_eligible_page( $candidate ) ) ) {
						$wiki_home_ids[ $cid ] = true;
					}
				}
			}

			$nested_homes     = array();
			$readable_entries = array();
			foreach ( $all_pages as $page ) {
				if ( ! $page instanceof WP_Post || (int) $page->ID === $resolved_root_id ) {
					continue;
				}

				if ( ! self::can_read_page( $page, $resolved_user_id ) ) {
					continue;
				}

				$readable_chain = array( self::safe_page_title( $page ) );
				$visited        = array( (int) $page->ID => true );
				$parent_id      = (int) $page->post_parent;
				$reaches_root   = false;
				$hidden_parent  = false;

				while ( $parent_id > 0 && ! isset( $visited[ $parent_id ] ) ) {
					$visited[ $parent_id ] = true;
					if ( isset( $pages_by_id[ $parent_id ] ) ) {
						$ancestor = $pages_by_id[ $parent_id ];
					} else {
						$ancestor = get_post( $parent_id );
						if ( ! $ancestor instanceof WP_Post || ! self::is_eligible_page( $ancestor ) ) {
							break;
						}
						$pages_by_id[ $parent_id ] = $ancestor;
						if ( self::is_explicit_home( $ancestor ) || ( $configured_root > 0 && $parent_id === $configured_root ) ) {
							$wiki_home_ids[ $parent_id ] = true;
						}
					}

					if ( self::can_read_page( $ancestor, $resolved_user_id ) ) {
						$readable_chain[] = self::safe_page_title( $ancestor );
					} elseif ( $inventory ) {
						break;
					} else {
						$hidden_parent = true;
					}

					if ( $parent_id === $resolved_root_id ) {
						$reaches_root = true;
						break;
					}

					// Do not cross into another wiki home's subtree (readable or restricted).
					if ( isset( $wiki_home_ids[ $parent_id ] ) ) {
						break;
					}

					$parent_id = (int) $ancestor->post_parent;
				}

				if ( ! $reaches_root ) {
					continue;
				}

				$readable_chain = array_reverse( $readable_chain );
				if ( isset( $wiki_home_ids[ (int) $page->ID ] ) && self::matches_query( implode( ' / ', $readable_chain ), $query ) ) {
					$nested_homes[] = array(
						'id'    => (int) $page->ID,
						'title' => self::safe_page_title( $page ),
						'url'   => get_permalink( $page ),
						'path'  => $readable_chain,
					);
				}

				$entry = self::format_page_entry( $page, $readable_chain, $resolved_user_id, $resolved_root_id, $hidden_parent ? array() : $definitions );
				if ( ! $include_uncategorized && null === $entry['section'] ) {
					// Legacy Home requires a valid assignment. A private parent hides
					// that assignment from filters and counts, but the link can remain.
					if ( ! $hidden_parent || null === self::resolve_page_section_for_home( $page->ID, $resolved_root_id, $definitions ) ) {
						continue;
					}
					$section_labels[ self::SECTION_UNCATEGORIZED ] = __( 'Uncategorized', 'wp-mem' );
				}
				$entry['canAssignSection'] = $entry['canReview'] && ! $hidden_parent;

				$readable_entries[] = $entry;
			}

			// Derive the available filters from readable members only.
			$owners_map     = array();
			$section_counts = array();
			foreach ( $section_labels as $sec_key => $sec_label ) {
				$section_counts[ $sec_key ] = 0;
			}

			foreach ( $readable_entries as $entry ) {
				if ( $entry['ownerId'] > 0 && is_string( $entry['ownerName'] ) && '' !== $entry['ownerName'] ) {
					$owners_map[ (int) $entry['ownerId'] ] = array(
						'id'   => (int) $entry['ownerId'],
						'name' => $entry['ownerName'],
					);
				}

				$sec_key = $entry['section'] ?? self::SECTION_UNCATEGORIZED;
				if ( ! isset( $section_counts[ $sec_key ] ) ) {
					$section_counts[ $sec_key ] = 0;
				}
				++$section_counts[ $sec_key ];
			}

			$owners = array_values( $owners_map );
			usort(
				$owners,
				static function ( array $a, array $b ) {
					$cmp = strcasecmp( $a['name'], $b['name'] );
					return 0 !== $cmp ? $cmp : ( $a['id'] <=> $b['id'] );
				}
			);

			$available_sections = array();
			foreach ( $section_labels as $sec_key => $sec_label ) {
				$available_sections[] = array(
					'key'   => $sec_key,
					'label' => $sec_label,
					'count' => (int) ( $section_counts[ $sec_key ] ?? 0 ),
				);
			}

			// Apply filters before counting or paginating results.
			$sections = array();
			foreach ( array_keys( $section_labels ) as $sec_key ) {
				$sections[ $sec_key ] = array();
			}

			$counts           = array(
				'verified'     => 0,
				'needs_review' => 0,
			);
			$unreviewed_count = 0;
			$filtered_entries = array();

			foreach ( $readable_entries as $entry ) {
				if ( $owned_by_me && (int) $entry['ownerId'] !== $resolved_user_id ) {
					continue;
				}
				if ( $owner_id > 0 && (int) $entry['ownerId'] !== $owner_id ) {
					continue;
				}
				if ( ! self::matches_section_filter( $section_filter, $entry['section'] ?? self::SECTION_UNCATEGORIZED ) ) {
					continue;
				}

				$entry_status = $entry['reviewStatus'];
				if ( 'verified' === $review_status_filter && 'verified' !== $entry_status ) {
					continue;
				}
				if ( 'needs_review' === $review_status_filter && 'needs_review' !== $entry_status ) {
					continue;
				}
				if ( 'unreviewed' === $review_status_filter && null !== $entry_status && '' !== $entry_status ) {
					continue;
				}

				if ( '' !== $query ) {
					$haystack = implode(
						' ',
						array_filter(
							array(
								(string) $entry['title'],
								implode( ' / ', is_array( $entry['path'] ) ? $entry['path'] : array() ),
								(string) ( $entry['ownerName'] ?? '' ),
								(string) ( $entry['sectionLabel'] ?? __( 'Uncategorized', 'wp-mem' ) ),
								(string) ( $entry['section'] ?? '' ),
								(string) ( $entry['wikiCategory'] ?? '' ),
								(string) ( $entry['reviewNote'] ?? '' ),
								(string) ( $entry['reviewedByName'] ?? '' ),
							),
							'strlen'
						)
					);
					if ( ! self::matches_query( $haystack, $query ) ) {
						continue;
					}
				}

				$sec_key = $entry['section'] ?? self::SECTION_UNCATEGORIZED;
				if ( ! isset( $sections[ $sec_key ] ) ) {
					$sections[ $sec_key ] = array();
				}
				$sections[ $sec_key ][] = $entry;

				// Inventory uses a named bucket and reserves wikiCategory for legacy aliases.
				$entry['section']      = $sec_key;
				$entry['sectionLabel'] = $section_labels[ $sec_key ];
				$entry['wikiCategory'] = self::SECTION_TO_LEGACY_CATEGORY[ $sec_key ] ?? null;
				$filtered_entries[]    = $entry;

				if ( 'verified' === $entry_status || 'needs_review' === $entry_status ) {
					++$counts[ $entry_status ];
				} else {
					++$unreviewed_count;
				}
			}

			// Keep grouped counts aligned with filtered rows. The inventory choices above use all readable rows.
			$section_definitions = array();
			foreach ( $definitions as $def ) {
				$section_definitions[] = array(
					'key'            => $def['key'],
					'label'          => $def['label'],
					'count'          => count( $sections[ $def['key'] ] ?? array() ),
					'legacyCategory' => $def['legacyCategory'],
				);
			}

			// Sort matching readable items deterministically before pagination.
			$sorted_entries = $filtered_entries;
			if ( '' !== $sort_by ) {
				usort(
					$sorted_entries,
					static function ( array $a, array $b ) use ( $sort_by, $sort_dir ) {
						return self::compare_entries( $a, $b, $sort_by, $sort_dir );
					}
				);
			}

			$total_items  = count( $sorted_entries );
			$total_pages  = $total_items > 0 ? (int) ceil( $total_items / $per_page ) : 1;
			$current_page = min( $requested_page, $total_pages );
			$offset       = ( $current_page - 1 ) * $per_page;
			$paged_items  = array_slice( $sorted_entries, $offset, $per_page );

			return array(
				'rootPageId'           => $resolved_root_id,
				'configuredRootPageId' => in_array( $configured_root, array_column( $homes, 'id' ), true ) ? $configured_root : 0,
				'rootTitle'            => self::safe_page_title( $root_post ),
				'isWikiHome'           => $is_wiki_home,
				'isExplicitHome'       => $is_wiki_home,
				'includeUncategorized' => $include_uncategorized,
				'canManageSections'    => self::can_manage_sections( $resolved_root_id, $resolved_user_id ),
				'nestedHomes'          => $nested_homes,
				'view'                 => $effective_view,
				'totalPages'           => $total_items,
				'unreviewedCount'      => $unreviewed_count,
				'countsByStatus'       => $counts,
				'sections'             => $sections,
				'sectionDefinitions'   => $section_definitions,
				'availableSections'    => $available_sections,
				'owners'               => $owners,
				// Keep blank homes in the setup switcher. Only populated homes become shortcuts.
				'homes'                => $homes,
				'wikiHomes'            => function_exists( 'wp_mem_tree_resolve_wiki_homes' ) ? wp_mem_tree_resolve_wiki_homes( $resolved_user_id, $all_pages, $homes ) : array(),
				'items'                => array_values( $paged_items ),
				'pagination'           => array(
					'page'       => $current_page,
					'perPage'    => $per_page,
					'totalItems' => $total_items,
					'totalPages' => $total_pages,
					'hasMore'    => $current_page < $total_pages,
				),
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
				: self::empty_index( $homes, 'home', 20, $resolved_user_id );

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
			if ( ! self::can_access_page_sections( $post, $resolved_user_id ) ) {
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
		 * Keep one human decision's attribution, revision and reminder together.
		 * Content saves use a different lock and are still checked against the reviewed revision.
		 */
		private static function with_review_lock( $page_id, callable $save ) {
			$lock   = 'wp_mem_wiki_review_lock_' . (int) $page_id;
			$handle = wp_mem_lock_acquire( $lock, array( 'ttl' => 60 ) );
			if ( false === $handle ) {
				return new WP_Error(
					'wp_mem_review_busy',
					__( 'Another review is being saved for this page. Refresh the page before trying again.', 'wp-mem' ),
					array( 'status' => 409 )
				);
			}

			try {
				// Reload any review metadata cached before the previous writer finished.
				wp_mem_wiki_expiry_refresh_post_cache( $page_id );
				return $save();
			} finally {
				wp_mem_lock_release( $handle );
			}
		}

		/**
		 * Persist a wiki review status change after verifying editor capability.
		 *
		 * @param int         $page_id    Page ID.
		 * @param string      $status     'verified' or 'needs_review'.
		 * @param string      $note       Optional review note.
		 * @param int         $user_id    Actor user ID (defaults to current user).
		 * @param string|null $category   Optional wiki category or section update.
		 * @param mixed       $expires_at Optional future deadline for verification. Null or empty for indefinite.
		 * @param bool        $retain_baseline Whether a metabox only edited the existing verified note or deadline.
		 * @return array|WP_Error
		 */
		public static function set_review_status( $page_id, $status, $note = '', $user_id = 0, $category = null, $expires_at = null, $retain_baseline = false ) {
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
				if ( ! self::can_access_page_sections( $post, $resolved_user_id ) ) {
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

			$parsed_deadline = null;
			if ( 'needs_review' === $clean_status ) {
				if ( null !== $expires_at && ( ! is_string( $expires_at ) || '' !== trim( $expires_at ) ) ) {
					return new WP_Error(
						'invalid_expiry',
						__( 'An expiry deadline can only be set when verifying a page.', 'wp-mem' ),
						array( 'status' => 400 )
					);
				}
			} elseif ( function_exists( 'wp_mem_wiki_expiry_parse_deadline' ) ) {
				$parsed_deadline = wp_mem_wiki_expiry_parse_deadline( $expires_at );
				if ( is_wp_error( $parsed_deadline ) ) {
					return $parsed_deadline;
				}
			}

			return self::with_review_lock(
				$post->ID,
				static fn() => self::save_review_decision( $post, $clean_status, $note, $resolved_user_id, $section_update, $owning_home_id, $parsed_deadline, $retain_baseline )
			);
		}

		/** Apply a validated decision under the page's review lock, using the original content snapshot. */
		private static function save_review_decision( $post, $clean_status, $note, $resolved_user_id, $section_update, $owning_home_id, $parsed_deadline, $retain_baseline ) {
			$now         = function_exists( 'wp_mem_wiki_expiry_now' ) ? wp_mem_wiki_expiry_now() : time();
			$clean_note  = sanitize_textarea_field( (string) $note );
			$reviewed_at = gmdate( 'Y-m-d\TH:i:s\Z', $now );

			if ( $retain_baseline && 'verified' !== get_post_meta( $post->ID, self::META_REVIEW_STATUS, true ) ) {
				return new WP_Error( 'wp_mem_stale_review', __( 'The page changed. Review the saved page before verifying it again.', 'wp-mem' ), array( 'status' => 409 ) );
			}

			update_post_meta( $post->ID, self::META_REVIEWED_BY, $resolved_user_id );
			update_post_meta( $post->ID, self::META_REVIEWED_AT, $reviewed_at );
			update_post_meta( $post->ID, self::META_REVIEW_NOTE, $clean_note );

			if ( ! $retain_baseline ) {
				// End verification before cleanup so an overlapping edit cannot
				// attribute a manual decision to a content change.
				if ( 'needs_review' === $clean_status ) {
					update_post_meta( $post->ID, self::META_REVIEW_STATUS, $clean_status );
				}
				// On renewal, compare edits with the new revision before installing its deadline.
				if ( function_exists( 'wp_mem_wiki_record_baseline' ) ) {
					wp_mem_wiki_record_baseline( $post, $clean_status );
				}
			}
			if ( function_exists( 'wp_mem_wiki_expiry_apply_review' ) ) {
				wp_mem_wiki_expiry_apply_review( (int) $post->ID, $clean_status, $parsed_deadline );
			}
			if ( ! $retain_baseline && 'verified' === $clean_status ) {
				// Confirm edits that landed before the verified status was visible.
				update_post_meta( $post->ID, self::META_REVIEW_STATUS, $clean_status );
				if ( function_exists( 'wp_mem_wiki_confirm_verification' ) ) {
					wp_mem_wiki_confirm_verification( $post );
				}
			}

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
						if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
							return new WP_Error(
								'forbidden',
								__( 'You do not have permission to read the wiki index.', 'wp-mem' ),
								array( 'status' => is_user_logged_in() ? 403 : 401 )
							);
						}
						return true;
					},
					'args'                => array(
						'root_page_id'          => array(
							'type'              => 'integer',
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
						'view'                  => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => array( __CLASS__, 'sanitize_view' ),
						),
						'search'                => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'query'                 => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'owner'                 => array(
							'type'              => 'integer',
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
						'owned_by_me'           => array(
							'type'              => 'boolean',
							'default'           => false,
							'sanitize_callback' => 'rest_sanitize_boolean',
						),
						'section'               => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_key',
						),
						'category'              => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_key',
						),
						'review_status'         => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_key',
						),
						'include_uncategorized' => array(
							'type'              => 'boolean',
							'default'           => false,
							'sanitize_callback' => 'rest_sanitize_boolean',
						),
						'sort_by'               => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => array( __CLASS__, 'sanitize_sort_by' ),
						),
						'sort_direction'        => array(
							'type'              => 'string',
							'default'           => 'asc',
							'sanitize_callback' => array( __CLASS__, 'sanitize_sort_direction' ),
						),
						'page'                  => array(
							'type'              => 'integer',
							'default'           => 1,
							'minimum'           => 1,
							'sanitize_callback' => 'absint',
						),
						'per_page'              => array(
							'type'              => 'integer',
							'default'           => 20,
							'minimum'           => 1,
							'maximum'           => 100,
							'sanitize_callback' => 'absint',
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
						'expires_at'   => array(
							'required' => false,
						),
						'expiresAt'    => array(
							'required' => false,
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
		 * REST callback: return the capability-filtered wiki index and inventory.
		 *
		 * @param WP_REST_Request $request REST request.
		 * @return WP_REST_Response
		 */
		public static function rest_get_index( WP_REST_Request $request ) {
			$root_page_id = absint( $request->get_param( 'root_page_id' ) );
			$search       = (string) $request->get_param( 'search' );
			if ( '' === trim( $search ) ) {
				$search = (string) $request->get_param( 'query' );
			}
			$options = array(
				'view'                  => (string) $request->get_param( 'view' ),
				'query'                 => $search,
				'owner'                 => absint( $request->get_param( 'owner' ) ),
				'owned_by_me'           => (bool) $request->get_param( 'owned_by_me' ),
				'section'               => (string) $request->get_param( 'section' ),
				'category'              => (string) $request->get_param( 'category' ),
				'review_status'         => (string) $request->get_param( 'review_status' ),
				'include_uncategorized' => (bool) $request->get_param( 'include_uncategorized' ),
				'sort_by'               => (string) $request->get_param( 'sort_by' ),
				'sort_direction'        => (string) $request->get_param( 'sort_direction' ),
				'page'                  => max( 1, absint( $request->get_param( 'page' ) ) ),
				'per_page'              => max( 1, min( 100, absint( $request->get_param( 'per_page' ) ) ?: 20 ) ),
			);

			return rest_ensure_response( self::build_index( $root_page_id, 0, $options ) );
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
			$expires_at   = null;
			if ( $request->has_param( 'expires_at' ) ) {
				$expires_at = $request->get_param( 'expires_at' );
			} elseif ( $request->has_param( 'expiresAt' ) ) {
				$expires_at = $request->get_param( 'expiresAt' );
			}

			$updated = self::set_review_status( $page_id, $status, $note, get_current_user_id(), $category, $expires_at );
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
			$home_readable  = self::can_access_page_sections( $post );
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

				<p class="description" data-wp-mem-wiki-expiry>
					<?php
					if ( 'content_changed' === $entry['reviewStatusReason'] ) {
						esc_html_e( 'Page changed since verification.', 'wp-mem' );
					} elseif ( ! empty( $entry['reviewExpired'] ) && ! empty( $entry['reviewExpiresAtLocal'] ) ) {
						printf(
							/* translators: %s: site-local verification expiry date and time */
							esc_html__( 'Verification expired %s', 'wp-mem' ),
							esc_html( (string) $entry['reviewExpiresAtLocal'] )
						);
					} elseif ( 'verified' === $entry['reviewStatus'] && ! empty( $entry['reviewExpiresAtLocal'] ) ) {
						printf(
							/* translators: %s: site-local verification expiry date and time */
							esc_html__( 'Expires %s', 'wp-mem' ),
							esc_html( (string) $entry['reviewExpiresAtLocal'] )
						);
					} elseif ( 'verified' === $entry['reviewStatus'] ) {
						esc_html_e( 'No expiry', 'wp-mem' );
					}
					?>
				</p>

				<?php
				$is_expired_review    = ! empty( $entry['reviewExpired'] );
				$selected_box_status  = $is_expired_review ? 'expired' : (string) ( $entry['reviewStatus'] ?? '' );
				$initial_expiry_input = $is_expired_review ? '' : (string) ( $entry['reviewExpiresAtInput'] ?? '' );
				?>
				<p>
					<label for="wp-mem-wiki-review-status"><strong><?php esc_html_e( 'Review status', 'wp-mem' ); ?></strong></label><br />
					<select
						id="wp-mem-wiki-review-status"
						name="wp_mem_wiki_review_status"
						class="widefat"
						<?php disabled( ! $can_review ); ?>
					>
						<?php if ( $is_expired_review ) : ?>
							<option value="expired" <?php selected( $selected_box_status, 'expired' ); ?>><?php esc_html_e( 'Expired — choose review action', 'wp-mem' ); ?></option>
						<?php endif; ?>
						<option value="" <?php selected( $selected_box_status, '' ); ?>><?php esc_html_e( 'Unreviewed', 'wp-mem' ); ?></option>
						<option value="verified" <?php selected( $selected_box_status, 'verified' ); ?>><?php esc_html_e( 'Verified', 'wp-mem' ); ?></option>
						<option value="needs_review" <?php selected( $selected_box_status, 'needs_review' ); ?>><?php esc_html_e( 'Needs review', 'wp-mem' ); ?></option>
					</select>
				</p>

				<p>
					<label for="wp-mem-wiki-review-expires-at">
						<strong>
							<?php
							printf(
								/* translators: %s: WordPress site timezone label */
								esc_html__( 'Verification expiry (%s)', 'wp-mem' ),
								esc_html( (string) $entry['siteTimezone'] )
							);
							?>
						</strong>
					</label><br />
					<input
						id="wp-mem-wiki-review-expires-at"
						type="datetime-local"
						name="wp_mem_wiki_review_expires_at"
						value="<?php echo esc_attr( $initial_expiry_input ); ?>"
						class="widefat"
						data-wp-mem-wiki-expiry-input="<?php echo esc_attr( (string) ( $entry['reviewExpiresAt'] ?? '' ) ); ?>"
						<?php disabled( ! $can_review ); ?>
					/>
					<input type="hidden" name="wp_mem_wiki_initial_status" value="<?php echo esc_attr( $selected_box_status ); ?>" />
					<input type="hidden" name="wp_mem_wiki_initial_note" value="<?php echo esc_attr( (string) ( $entry['reviewNote'] ?? '' ) ); ?>" />
					<input type="hidden" name="wp_mem_wiki_initial_expires_at" value="<?php echo esc_attr( $initial_expiry_input ); ?>" />
					<span class="description"><?php esc_html_e( 'Leave blank for no expiry.', 'wp-mem' ); ?></span>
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

				<?php
				$metabox_error_key = 'wp_mem_wiki_mb_err_' . get_current_user_id() . '_' . (int) $post->ID;
				$raw_metabox_error = get_transient( $metabox_error_key );
				$metabox_error     = '';
				if ( is_array( $raw_metabox_error ) && ! empty( $raw_metabox_error['message'] ) ) {
					$metabox_error = (string) $raw_metabox_error['message'];
					if ( ! empty( $raw_metabox_error['skip_loader_get'] ) ) {
						// Gutenberg's background meta-box-loader POST follows a 302 GET without the query flag;
						// preserve the notice for the next interactive editor render.
						set_transient(
							$metabox_error_key,
							array(
								'message'         => $metabox_error,
								'skip_loader_get' => false,
							),
							60
						);
					} else {
						delete_transient( $metabox_error_key );
					}
				} elseif ( is_string( $raw_metabox_error ) && '' !== $raw_metabox_error ) {
					$metabox_error = $raw_metabox_error;
					delete_transient( $metabox_error_key );
				}
				?>
				<p class="description" role="status" aria-live="polite" data-wp-mem-wiki-feedback>
					<?php echo esc_html( $metabox_error ); ?>
				</p>
			</div>
			<?php
		}

		/**
		 * Keep the original seconds and UTC offset when a classic form echoes the
		 * displayed minute. The review write still checks that it is in the future.
		 *
		 * @param string $input Submitted local time, or empty for indefinite.
		 * @param array  $state Stored verification and its site-local display value.
		 * @return string
		 */
		private static function classic_expiry_value( $input, array $state ) {
			return '' !== $input && $input === ( $state['expiresAtInput'] ?? null ) ? $state['expiresAt'] : $input;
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
					&& self::can_access_page_sections( $post ) ) {
					$current = self::resolve_page_section_for_home( $post_id, $home_id );
					if ( $category !== ( $current['legacyCategory'] ?? $current['key'] ?? '' ) ) {
						self::set_page_section( $post_id, $category, get_current_user_id() );
					}
				}
			}

			// A partial save can submit only the home or section controls.
			// Only the explicit empty option means "Unreviewed".
			if ( ! isset( $_POST['wp_mem_wiki_review_status'] ) || ! is_string( $_POST['wp_mem_wiki_review_status'] ) ) {
				return;
			}
			$raw_next_status = sanitize_key( wp_unslash( $_POST['wp_mem_wiki_review_status'] ) );
			if ( '' !== $_POST['wp_mem_wiki_review_status'] && 'expired' !== $raw_next_status && ! in_array( $raw_next_status, self::VALID_STATUSES, true ) ) {
				return;
			}
			$next_status     = self::sanitize_review_status( $raw_next_status );
			$next_note       = isset( $_POST['wp_mem_wiki_review_note'] )
				? sanitize_textarea_field( wp_unslash( $_POST['wp_mem_wiki_review_note'] ) )
				: '';
			$next_expiry     = isset( $_POST['wp_mem_wiki_review_expires_at'] )
				? sanitize_text_field( wp_unslash( $_POST['wp_mem_wiki_review_expires_at'] ) )
				: '';

			$expiry_state       = function_exists( 'wp_mem_wiki_expiry_get_page_state' )
				? wp_mem_wiki_expiry_get_page_state( (int) $post_id )
				: array( 'expired' => false );
			$raw_initial_status = isset( $_POST['wp_mem_wiki_initial_status'] )
				? sanitize_key( wp_unslash( $_POST['wp_mem_wiki_initial_status'] ) )
				: ( ! empty( $expiry_state['expired'] )
					? 'expired'
					: self::sanitize_review_status( get_post_meta( $post_id, self::META_REVIEW_STATUS, true ) ) );
			$initial_status     = 'expired' === $raw_initial_status
				? 'expired'
				: self::sanitize_review_status( $raw_initial_status );
			$initial_note       = isset( $_POST['wp_mem_wiki_initial_note'] )
				? sanitize_textarea_field( wp_unslash( $_POST['wp_mem_wiki_initial_note'] ) )
				: (string) get_post_meta( $post_id, self::META_REVIEW_NOTE, true );
			$initial_expiry     = isset( $_POST['wp_mem_wiki_initial_expires_at'] )
				? sanitize_text_field( wp_unslash( $_POST['wp_mem_wiki_initial_expires_at'] ) )
				: '';

			$error_key = 'wp_mem_wiki_mb_err_' . get_current_user_id() . '_' . (int) $post_id;
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Core Gutenberg meta-box-loader flag; nonce verified above via wp_mem_wiki_meta_box.
			$is_meta_box_loader = isset( $_REQUEST['meta-box-loader'] ) && '1' === sanitize_key( wp_unslash( $_REQUEST['meta-box-loader'] ) );
			$record_mb_error    = static function ( $message ) use ( $error_key, $is_meta_box_loader ) {
				set_transient(
					$error_key,
					array(
						'message'         => (string) $message,
						'skip_loader_get' => $is_meta_box_loader,
					),
					60
				);
			};

			// An editor that opened with Verified must not renew it via a stale note or date.
			if ( 'verified' === $initial_status && 'verified' === $next_status && 'content_changed' === ( $expiry_state['statusReason'] ?? null ) ) {
				if ( $next_note !== $initial_note || $next_expiry !== $initial_expiry ) {
					$record_mb_error( __( 'The page changed. Review the saved page before verifying it again.', 'wp-mem' ) );
				}
				return;
			}

			// Preserve expired human review history and active reminders until the reviewer makes
			// an explicit status decision (Verified, Needs review, or Unreviewed).
			if ( 'expired' === $raw_next_status ) {
				if ( $next_note !== $initial_note || $next_expiry !== $initial_expiry ) {
					$record_mb_error(
						__( 'This verification has expired. Choose Verified to renew it or Needs review to record a new review decision before saving note or expiry changes.', 'wp-mem' )
					);
				}
				return;
			}

			if ( '' === $next_status ) {
				if ( '' !== $initial_status ) {
					$result = self::with_review_lock(
						$post_id,
						static function () use ( $post_id, $post ) {
							delete_post_meta( $post_id, self::META_REVIEW_STATUS );
							delete_post_meta( $post_id, self::META_REVIEWED_BY );
							delete_post_meta( $post_id, self::META_REVIEWED_AT );
							delete_post_meta( $post_id, self::META_REVIEW_NOTE );
							if ( function_exists( 'wp_mem_wiki_record_baseline' ) ) {
								wp_mem_wiki_record_baseline( $post, '' );
							}
							wp_mem_wiki_expiry_clear_page( (int) $post_id );
						}
					);
					if ( is_wp_error( $result ) ) {
						$record_mb_error( $result->get_error_message() );
					} else {
						delete_transient( $error_key );
					}
				}
			} elseif ( $next_status !== $initial_status || $next_note !== $initial_note || $next_expiry !== $initial_expiry ) {
				// Switching an already-verified (or expired-while-open) page to Needs review should
				// succeed without forcing the editor to manually clear a prefilled expiry input,
				// while still rejecting a freshly entered expiry on Needs review.
				$expires_for_review = self::classic_expiry_value( $next_expiry, $expiry_state );
				if ( 'needs_review' === $next_status && ( '' === $next_expiry || $next_expiry === $initial_expiry ) ) {
					$expires_for_review = null;
				}

				$result = self::set_review_status(
					$post_id,
					$next_status,
					$next_note,
					get_current_user_id(),
					null,
					$expires_for_review,
					'verified' === $initial_status && 'verified' === $next_status
				);
				if ( is_wp_error( $result ) ) {
					$record_mb_error( $result->get_error_message() );
				} else {
					delete_transient( $error_key );
				}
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
						'updated'            => __( 'Review status updated.', 'wp-mem' ),
						'sectionUpdated'     => __( 'Page section updated.', 'wp-mem' ),
						'sectionError'       => __( 'Could not update page section.', 'wp-mem' ),
						'sectionsUpdated'    => __( 'Wiki sections updated.', 'wp-mem' ),
						'rootUpdated'        => __( 'Wiki root updated.', 'wp-mem' ),
						'homeEnabled'        => __( 'Turned into a wiki.', 'wp-mem' ),
						'homeDisabled'       => __( 'Wiki mode removed.', 'wp-mem' ),
						'turnIntoWiki'       => __( 'Turn into wiki', 'wp-mem' ),
						'undoWiki'           => __( 'Undo wiki', 'wp-mem' ),
						'forbidden'          => __( 'You do not have permission to update this page.', 'wp-mem' ),
						'error'              => __( 'Could not update wiki review status.', 'wp-mem' ),
						'emptySection'       => __( 'No accessible pages in this section.', 'wp-mem' ),
						'reviewedMeta'       => __( 'Last reviewed by %1$s on %2$s', 'wp-mem' ),
						'notReviewed'        => __( 'Not yet reviewed.', 'wp-mem' ),
						'edit'               => __( 'Edit', 'wp-mem' ),
						'reviewNote'         => __( 'Review note', 'wp-mem' ),
						'reviewNoteFor'      => __( 'for %s', 'wp-mem' ),
						'optionalNote'       => __( 'Optional note', 'wp-mem' ),
						'readOnly'           => __( 'Read only', 'wp-mem' ),
						'uncategorized'      => __( 'Uncategorized', 'wp-mem' ),
						'sectionLabel'       => __( 'Section', 'wp-mem' ),
						'sectionFor'         => __( 'Section for %s', 'wp-mem' ),
						'expiryLabel'        => __( 'Expiry', 'wp-mem' ),
						'expiryFor'          => __( 'for %1$s (%2$s)', 'wp-mem' ),
						'expiresOn'          => __( 'Expires %s', 'wp-mem' ),
						'contentChanged'     => __( 'Page changed since verification.', 'wp-mem' ),
						'expiredOn'          => __( 'Verification expired %s', 'wp-mem' ),
						'noExpiry'           => __( 'No expiry', 'wp-mem' ),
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
			$expires_at   = ( 'verified' === $status && isset( $_POST['expires_at'] ) )
				? sanitize_text_field( wp_unslash( $_POST['expires_at'] ) )
				: null;
			if ( ! empty( $expires_at ) && function_exists( 'wp_mem_wiki_expiry_get_page_state' ) ) {
				$expires_at = self::classic_expiry_value( $expires_at, wp_mem_wiki_expiry_get_page_state( $page_id ) );
			}

			$result = self::set_review_status( $page_id, $status, $note, 0, null, $expires_at );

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
				$root_choice_args = array(
					'post_type'      => 'page',
					'post_status'    => array( 'publish', 'private', 'draft' ),
					'orderby'        => array(
						'title' => 'ASC',
						'ID'    => 'ASC',
					),
					'no_found_rows'  => true,
				);
				$candidates       = function_exists( 'wp_mem_workspace_posts' )
					? wp_mem_workspace_posts( $root_choice_args, array( 'user_id' => get_current_user_id() ) )
					: get_posts( $root_choice_args + array( 'posts_per_page' => 250 ) );
				$seen_choices     = array();
				foreach ( $candidates as $candidate ) {
					if ( $candidate instanceof WP_Post && self::can_read_page( $candidate ) ) {
						$seen_choices[ (int) $candidate->ID ] = true;
						$accessible_pages[]                   = $candidate;
					}
				}
				if ( $root_page_id > 0 && ! isset( $seen_choices[ $root_page_id ] ) ) {
					$current_root_post = get_post( $root_page_id );
					if ( $current_root_post instanceof WP_Post && self::can_read_page( $current_root_post ) ) {
						array_unshift( $accessible_pages, $current_root_post );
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
											<?php if ( 'content_changed' === $item['reviewStatusReason'] ) : ?>
												<div class="description" data-wp-mem-wiki-expiry><?php esc_html_e( 'Page changed since verification.', 'wp-mem' ); ?></div>
											<?php elseif ( ! empty( $item['reviewExpired'] ) && ! empty( $item['reviewExpiresAtLocal'] ) ) : ?>
												<div class="description" data-wp-mem-wiki-expiry>
													<?php
													printf(
														/* translators: %s: site-local verification expiry date and time */
														esc_html__( 'Verification expired %s', 'wp-mem' ),
														esc_html( (string) $item['reviewExpiresAtLocal'] )
													);
													?>
												</div>
											<?php elseif ( 'verified' === $item['reviewStatus'] && ! empty( $item['reviewExpiresAtLocal'] ) ) : ?>
												<div class="description" data-wp-mem-wiki-expiry>
													<?php
													printf(
														/* translators: %s: site-local verification expiry date and time */
														esc_html__( 'Expires %s', 'wp-mem' ),
														esc_html( (string) $item['reviewExpiresAtLocal'] )
													);
													?>
												</div>
											<?php elseif ( 'verified' === $item['reviewStatus'] ) : ?>
												<div class="description" data-wp-mem-wiki-expiry><?php esc_html_e( 'No expiry', 'wp-mem' ); ?></div>
											<?php endif; ?>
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
														<label for="wp-mem-wiki-expiry-<?php echo esc_attr( (string) $item['id'] ); ?>"><?php
															echo esc_html__( 'Expiry', 'wp-mem' ) . ' ';
															printf(
																'<span class="screen-reader-text">%s</span>',
																esc_html(
																	sprintf(
																		/* translators: 1: Page title, 2: site timezone */
																		__( 'for %1$s (%2$s)', 'wp-mem' ),
																		(string) $item['title'],
																		(string) ( $item['siteTimezone'] ?? 'UTC' )
																	)
																)
															);
														?></label>
														<input
															id="wp-mem-wiki-expiry-<?php echo esc_attr( (string) $item['id'] ); ?>"
															type="datetime-local"
															name="expires_at"
															value="<?php echo esc_attr( ! empty( $item['reviewExpired'] ) ? '' : (string) ( $item['reviewExpiresAtInput'] ?? '' ) ); ?>"
															data-wp-mem-wiki-expiry-input="<?php echo esc_attr( (string) ( $item['reviewExpiresAt'] ?? '' ) ); ?>"
															style="max-width:190px;"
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
													<?php if ( ! empty( $section_defs ) && ( $item['canAssignSection'] ?? true ) ) : ?>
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
			$matched        = self::can_access_page_sections( $post_id )
				? self::resolve_page_section_for_home( (int) $post_id, $owning_home_id )
				: null;
			$status         = function_exists( 'wp_mem_wiki_expiry_get_page_state' )
				? (string) ( wp_mem_wiki_expiry_get_page_state( (int) $post_id )['effectiveStatus'] ?? '' )
				: self::sanitize_review_status( get_post_meta( $post_id, self::META_REVIEW_STATUS, true ) );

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
