<?php
/**
 * Feature #38: Extend linked pages into a shared wiki with review status.
 *
 * Provides WordPress page post-meta persistence for wiki categorization and
 * verification/review state, strict per-user capability filtering, REST API
 * endpoints, page editor meta box, Pages list column, Wiki Index admin screen,
 * and shortcode rendering.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_Mem_Feature_38_Wiki' ) ) {
	/**
	 * Shared wiki index and review workflow runtime for WordPress pages.
	 */
	final class WP_Mem_Feature_38_Wiki {
		const OPTION_ROOT_PAGE_ID = 'wp_mem_wiki_root_page_id';

		// Shared interfaces with #492 (homes) and #498 (custom per-handbook sections).
		const META_WIKI_HOME     = '_wp_mem_wiki_home';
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

		const VALID_CATEGORIES         = array( 'guide', 'policy', 'decision' );
		const VALID_STATUSES           = array( 'verified', 'needs_review' );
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
			add_filter( 'rest_pre_insert_page', array( __CLASS__, 'guard_rest_page_section_meta' ), 10, 2 );
			add_action( 'add_meta_boxes', array( __CLASS__, 'register_meta_box' ) );
			add_action( 'save_post_page', array( __CLASS__, 'save_meta_box' ), 10, 2 );
			add_action( 'admin_menu', array( __CLASS__, 'register_admin_page' ) );
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
			add_action( 'admin_post_wp_mem_wiki_set_review', array( __CLASS__, 'handle_admin_post_review' ) );
			add_action( 'admin_post_wp_mem_wiki_set_root', array( __CLASS__, 'handle_admin_post_root' ) );
			add_filter( 'manage_pages_columns', array( __CLASS__, 'add_pages_column' ) );
			add_action( 'manage_pages_custom_column', array( __CLASS__, 'render_pages_column' ), 10, 2 );
		}

		/**
		 * Register wiki post meta on WordPress pages with editor capability checks.
		 */
		public static function register_meta() {
			// A meta auth callback controls writes. Limit reads to core's edit context too.
			$edit_only             = array( 'schema' => array( 'context' => array( 'edit' ) ) );
			$auth_callback         = static function ( $allowed, $meta_key, $post_id ) {
				return self::can_review_page( (int) $post_id );
			};
			$section_auth_callback = static function ( $allowed, $meta_key, $post_id ) {
				$pid = (int) $post_id;
				if ( ! self::can_review_page( $pid ) ) {
					return false;
				}
				$post = get_post( $pid );
				if ( ! $post instanceof WP_Post ) {
					return false;
				}
				return ! self::resolve_viewer_wiki_home( $post )['sectionBlocked'];
			};

			// Internal section definitions and owning-home references are managed server-side;
			// keep them out of generic /wp/v2/pages metadata round trips so Gutenberg cannot
			// disclose hidden handbook references or overwrite default sections with [].
			register_post_meta(
				'page',
				self::META_SECTIONS,
				array(
					'type'              => 'array',
					'single'            => true,
					'show_in_rest'      => false,
					'sanitize_callback' => array( __CLASS__, 'sanitize_sections_meta' ),
					'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
						return current_user_can( 'edit_pages' ) && self::can_review_page( (int) $post_id );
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
					'auth_callback'     => $section_auth_callback,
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
					'auth_callback'     => $section_auth_callback,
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
		 * Register shortcode for embedding the capability-filtered wiki index.
		 */
		public static function register_shortcode() {
			add_shortcode( 'wp_mem_wiki_index', array( __CLASS__, 'render_shortcode' ) );
		}

		/**
		 * Return the default section definitions (Guides, Policies, Decisions) matching #498.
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
		 * Normalize a section display label by sanitizing and collapsing whitespace.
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
		 * Accepts legacy category values (guide, policy, decision) and custom section keys (#498).
		 *
		 * @param mixed $value Raw category or section key.
		 * @return string
		 */
		public static function sanitize_category( $value ) {
			return self::sanitize_section_key( $value );
		}

		/**
		 * Sanitize the _wp_mem_wiki_sections post meta array on a wiki home page (#498 shared model).
		 *
		 * Preserves empty arrays so removing all sections does not silently revert to defaults.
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
		 * Determine whether a user is allowed to change wiki review status for a page.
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

			$resolved_user_id = $user_id > 0 ? (int) $user_id : get_current_user_id();
			if ( $resolved_user_id <= 0 ) {
				return false;
			}

			$allowed = user_can( $resolved_user_id, 'edit_post', $post->ID );

			/**
			 * Filter whether a user can update wiki review state for a page.
			 *
			 * @param bool $allowed          Default edit_post capability result.
			 * @param int  $page_id          Page post ID.
			 * @param int  $resolved_user_id User ID being evaluated.
			 */
			return (bool) apply_filters( 'wp_mem_user_can_review_wiki_page', $allowed, (int) $post->ID, $resolved_user_id );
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
		 * Check whether a page is eligible to participate in a wiki (non-trashed, non-record page).
		 *
		 * @param WP_Post|int $page Page post object or ID.
		 * @return bool
		 */
		private static function is_eligible_page( $page ) {
			$post = $page instanceof WP_Post ? $page : get_post( absint( $page ) );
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
		 * Check whether a page is opted in as an explicit wiki home via shared _wp_mem_wiki_home meta (#492).
		 *
		 * @param WP_Post|int $page Page post object or ID.
		 * @return bool
		 */
		public static function is_explicit_wiki_home( $page ) {
			$post_id = $page instanceof WP_Post ? (int) $page->ID : absint( $page );
			if ( $post_id <= 0 ) {
				return false;
			}
			$raw = get_post_meta( $post_id, self::META_WIKI_HOME, true );
			return true === $raw || 1 === $raw || '1' === (string) $raw || 'true' === strtolower( (string) $raw );
		}

		/**
		 * Return readable wiki homes as a list of {id, title} objects (#492 shared interface).
		 *
		 * Places the legacy configured root first when readable (matching #501), followed by
		 * readable explicit _wp_mem_wiki_home pages ordered alphabetically, enforcing per-page
		 * read permissions before returning any entry.
		 *
		 * @param int $user_id Optional viewer user ID (defaults to current user).
		 * @return array<int, array{id: int, title: string}>
		 */
		public static function get_readable_homes( $user_id = 0 ) {
			$resolved_user_id = $user_id > 0 ? (int) $user_id : (int) get_current_user_id();
			$homes            = array();
			$seen             = array();

			$legacy_root_id = self::get_root_page_id();
			if ( $legacy_root_id > 0 ) {
				$legacy_root = get_post( $legacy_root_id );
				if ( $legacy_root instanceof WP_Post && self::can_read_page( $legacy_root, $resolved_user_id ) ) {
					$seen[ $legacy_root_id ] = true;
					$homes[]                 = array(
						'id'    => $legacy_root_id,
						'title' => self::safe_page_title( $legacy_root ),
					);
				}
			}

			$explicit_candidates = get_posts(
				array(
					'post_type'      => 'page',
					'post_status'    => array( 'publish', 'private', 'draft', 'pending', 'future' ),
					'posts_per_page' => -1,
					'orderby'        => array(
						'title' => 'ASC',
						'ID'    => 'ASC',
					),
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Small set of opted-in wiki home pages.
					'meta_query'     => array(
						array(
							'key'     => self::META_WIKI_HOME,
							'value'   => array( '1', 'true' ),
							'compare' => 'IN',
						),
					),
					'no_found_rows'  => true,
				)
			);

			foreach ( $explicit_candidates as $candidate ) {
				if ( ! $candidate instanceof WP_Post || ! self::is_explicit_wiki_home( $candidate ) ) {
					continue;
				}
				$id = (int) $candidate->ID;
				if ( isset( $seen[ $id ] ) || ! self::can_read_page( $candidate, $resolved_user_id ) ) {
					continue;
				}
				$seen[ $id ] = true;
				$homes[]     = array(
					'id'    => $id,
					'title' => self::safe_page_title( $candidate ),
				);
			}

			return $homes;
		}

		/**
		 * Return the active section definitions for a wiki home page (#498 shared model).
		 *
		 * Defaults to Guides, Policies, and Decisions when no _wp_mem_wiki_sections meta exists.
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

			$mapped = self::CATEGORY_TO_SECTION[ $raw ] ?? $raw;
			foreach ( $definitions as $def ) {
				if ( $def['key'] === $mapped || $def['key'] === $raw ) {
					return $def;
				}
			}

			return null;
		}

		/**
		 * Resolve the nearest ancestor wiki home ID for a member page (structural, without entering another home).
		 *
		 * @param int $page_id Page ID.
		 * @return int Owning wiki home ID, or 0 if none.
		 */
		public static function get_owning_wiki_home_id( $page_id ) {
			$post = get_post( absint( $page_id ) );
			if ( ! $post instanceof WP_Post || ! self::is_eligible_page( $post ) ) {
				return 0;
			}

			$legacy_root_id = self::get_root_page_id();
			$cursor         = (int) $post->post_parent;
			$visited        = array( (int) $post->ID => true );

			while ( $cursor > 0 && ! isset( $visited[ $cursor ] ) ) {
				$visited[ $cursor ] = true;
				$candidate          = get_post( $cursor );
				if ( ! $candidate instanceof WP_Post || ! self::is_eligible_page( $candidate ) ) {
					break;
				}
				if ( self::is_explicit_wiki_home( $candidate ) || ( $legacy_root_id > 0 && $cursor === $legacy_root_id ) ) {
					return $cursor;
				}
				$cursor = (int) $candidate->post_parent;
			}

			return 0;
		}

		/**
		 * Resolve a page's effective section definition within a given wiki home (#498 shared model).
		 *
		 * Returns null when uncategorized, when the section is not defined in the handbook,
		 * or when the section originated in another handbook with a different section definition.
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
		 * Normalize a section or legacy category filter string to a section key.
		 *
		 * @param string                                                                 $value       Raw section or category filter.
		 * @param array<int, array{key: string, label: string, legacyCategory: ?string}> $definitions Optional active section definitions.
		 * @return string Empty string for 'all' or unset, otherwise normalized section key.
		 */
		private static function normalize_section_filter( $value, array $definitions = array() ) {
			$clean = is_string( $value ) ? sanitize_key( $value ) : '';
			if ( '' === $clean || 'all' === $clean ) {
				return '';
			}
			if ( self::SECTION_UNCATEGORIZED === $clean ) {
				return self::SECTION_UNCATEGORIZED;
			}
			if ( ! empty( $definitions ) ) {
				$matched = self::find_section_in_definitions( $clean, $definitions );
				if ( null !== $matched ) {
					return $matched['key'];
				}
			}
			if ( isset( self::CATEGORY_TO_SECTION[ $clean ] ) ) {
				return self::CATEGORY_TO_SECTION[ $clean ];
			}
			return $clean;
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
				: (string) $page->post_modified;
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
		 * Resolve a page's wiki home and ancestor visibility for a specific viewer without ever
		 * crossing a restricted intermediate ancestor or disclosing a hidden handbook (#492, #497, #498).
		 *
		 * @param WP_Post $page    Target page post object.
		 * @param int     $user_id Optional viewer user ID (defaults to current user).
		 * @return array{
		 *     isSelfHome: bool,
		 *     underReadableHome: bool,
		 *     readableHomeId: int,
		 *     readableHomeTitle: ?string,
		 *     readableParentHomeId: int,
		 *     sectionBlocked: bool
		 * }
		 */
		private static function resolve_viewer_wiki_home( WP_Post $page, $user_id = 0 ) {
			$resolved_user_id = $user_id > 0 ? (int) $user_id : (int) get_current_user_id();
			$legacy_root_id   = self::get_root_page_id();
			$is_self_home     = self::is_explicit_wiki_home( $page ) || ( $legacy_root_id > 0 && (int) $page->ID === $legacy_root_id );

			$readable_parent_home_id    = 0;
			$readable_parent_home_title = null;
			$section_blocked            = false;

			$cursor  = (int) $page->post_parent;
			$visited = array( (int) $page->ID => true );
			while ( $cursor > 0 && ! isset( $visited[ $cursor ] ) ) {
				$visited[ $cursor ] = true;
				$parent             = get_post( $cursor );
				if ( ! $parent instanceof WP_Post || ! self::is_eligible_page( $parent ) ) {
					break;
				}
				if ( ! self::can_read_page( $parent, $resolved_user_id ) ) {
					$section_blocked = true;
					break;
				}
				if ( self::is_explicit_wiki_home( $parent ) || ( $legacy_root_id > 0 && (int) $parent->ID === $legacy_root_id ) ) {
					$readable_parent_home_id    = (int) $parent->ID;
					$readable_parent_home_title = self::safe_page_title( $parent );
					break;
				}
				$cursor = (int) $parent->post_parent;
			}

			return array(
				'isSelfHome'           => $is_self_home,
				'underReadableHome'    => ! $is_self_home && $readable_parent_home_id > 0,
				'readableHomeId'       => $is_self_home ? (int) $page->ID : $readable_parent_home_id,
				'readableHomeTitle'    => $is_self_home ? self::safe_page_title( $page ) : $readable_parent_home_title,
				'readableParentHomeId' => $readable_parent_home_id,
				'sectionBlocked'       => $section_blocked,
			);
		}

		/**
		 * Format review, ownership, and section metadata for a single accessible page.
		 *
		 * Uses the credited WordPress post_author as the sole owner and keeps owner
		 * and reviewer strictly distinct (#497). Consumes #498 section definitions via
		 * resolve_page_section_for_home() so foreign or removed section keys fall back to uncategorized.
		 * When $withhold_section is true (e.g. a restricted ancestor or hidden handbook blocks visibility),
		 * section identifiers and labels are withheld so hidden handbook metadata is never disclosed.
		 *
		 * @param WP_Post    $page             Page object.
		 * @param array      $path             Readable ancestor titles from root to page.
		 * @param int        $user_id          Viewer user ID.
		 * @param int        $home_id          Optional owning wiki home ID for section resolution.
		 * @param array|null $definitions      Optional preloaded section definitions for $home_id.
		 * @param bool       $withhold_section Whether to withhold section metadata due to restricted ancestors/home.
		 * @return array
		 */
		public static function format_page_entry( WP_Post $page, array $path, $user_id = 0, $home_id = 0, ?array $definitions = null, $withhold_section = false ) {
			$matched_section = $withhold_section
				? null
				: self::resolve_page_section_for_home( (int) $page->ID, (int) $home_id, $definitions );
			$section_key     = null !== $matched_section ? $matched_section['key'] : self::SECTION_UNCATEGORIZED;
			$section_label   = null !== $matched_section ? $matched_section['label'] : __( 'Uncategorized', 'wp-mem' );
			$category        = null !== $matched_section ? ( $matched_section['legacyCategory'] ?? null ) : null;
			$review_status   = self::sanitize_review_status( get_post_meta( $page->ID, self::META_REVIEW_STATUS, true ) );
			$reviewed_by     = absint( get_post_meta( $page->ID, self::META_REVIEWED_BY, true ) );
			$reviewed_at     = (string) get_post_meta( $page->ID, self::META_REVIEWED_AT, true );
			$review_note     = (string) get_post_meta( $page->ID, self::META_REVIEW_NOTE, true );
			$can_review      = self::can_review_page( $page->ID, $user_id );

			$owner_id   = absint( $page->post_author );
			$owner_name = null;
			if ( $owner_id > 0 ) {
				$owner = get_userdata( $owner_id );
				if ( $owner instanceof WP_User ) {
					$display_name = '' !== trim( (string) $owner->display_name )
						? (string) $owner->display_name
						: (string) $owner->user_login;
					$owner_name   = wp_strip_all_tags( $display_name );
				}
			}

			$reviewer_name = null;
			if ( $reviewed_by > 0 ) {
				$reviewer = get_userdata( $reviewed_by );
				if ( $reviewer instanceof WP_User ) {
					$reviewer_name = wp_strip_all_tags( (string) $reviewer->display_name );
				}
			}

			return array(
				'id'             => (int) $page->ID,
				'title'          => self::safe_page_title( $page ),
				'url'            => get_permalink( $page ),
				'editUrl'        => $can_review ? get_edit_post_link( $page->ID, 'raw' ) : null,
				'path'           => $path,
				'ownerId'        => $owner_id,
				'ownerName'      => $owner_name,
				'section'        => $section_key,
				'sectionLabel'   => $section_label,
				'wikiCategory'   => $category,
				'reviewStatus'   => '' !== $review_status ? $review_status : null,
				'reviewedBy'     => $reviewed_by > 0 ? $reviewed_by : null,
				'reviewedByName' => $reviewer_name,
				'reviewedAt'     => '' !== $reviewed_at ? $reviewed_at : null,
				'reviewNote'     => '' !== $review_note ? $review_note : null,
				'modifiedAt'     => self::format_modified_at( $page ),
				'canReview'      => $can_review,
			);
		}

		/**
		 * Return wiki membership and review context for the workspace document reader
		 * without disclosing an inaccessible wiki home or crossing a restricted ancestor (#492, #497).
		 *
		 * @param WP_Post $page    Readable page post.
		 * @param int     $user_id Optional viewer user ID.
		 * @return array<string, mixed>|null
		 */
		public static function get_page_review_context( WP_Post $page, $user_id = 0 ) {
			if ( 'page' !== $page->post_type || ! self::can_read_page( $page, $user_id ) ) {
				return null;
			}

			$resolved_user_id = $user_id > 0 ? (int) $user_id : (int) get_current_user_id();
			$home_ctx         = self::resolve_viewer_wiki_home( $page, $resolved_user_id );
			$is_root          = $home_ctx['isSelfHome'];
			$in_wiki          = $home_ctx['underReadableHome'];
			$section_blocked  = $home_ctx['sectionBlocked'];
			$section_home_id  = $home_ctx['readableParentHomeId'];

			$definitions = $section_blocked
				? array()
				: self::get_sections_for_home( $section_home_id );
			$entry       = self::format_page_entry(
				$page,
				array( self::safe_page_title( $page ) ),
				$resolved_user_id,
				$section_home_id,
				$definitions,
				$section_blocked
			);
			$has_section = ! $section_blocked && self::SECTION_UNCATEGORIZED !== $entry['section'];
			$has_status  = null !== $entry['reviewStatus'] && '' !== $entry['reviewStatus'];

			if ( ! $is_root && ! $in_wiki && ! $has_section && ! $has_status ) {
				return null;
			}

			return array(
				'isRoot'            => $is_root,
				'inWiki'            => $in_wiki,
				'rootPageId'        => $home_ctx['readableHomeId'],
				'rootTitle'         => $home_ctx['readableHomeTitle'],
				'ownerId'           => $entry['ownerId'],
				'ownerName'         => $entry['ownerName'],
				'section'           => $entry['section'],
				'sectionLabel'      => $entry['sectionLabel'],
				'category'          => $entry['wikiCategory'],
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
		 * Compare two wiki entries deterministically for inventory sorting (#497).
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
			$resolved_user_id        = $user_id > 0 ? (int) $user_id : (int) get_current_user_id();
			$homes                   = self::get_readable_homes( $resolved_user_id );
			$configured_root         = self::get_root_page_id();
			$configured_root_page_id = in_array( $configured_root, array_column( $homes, 'id' ), true ) ? $configured_root : 0;

			// Explicit rootPageId requests stay strictly scoped (never falling back to another home).
			// Default requests prefer the configured root when readable and otherwise fall back to the first readable home (#501).
			$resolved_root_id = $root_page_id > 0 ? (int) $root_page_id : (int) ( $homes[0]['id'] ?? 0 );

			$view                 = self::sanitize_view( $options['view'] ?? '' );
			$effective_view       = '' !== $view ? $view : 'home';
			$owned_by_me          = ! empty( $options['ownedByMe'] ) || ! empty( $options['owned_by_me'] ) || 'owned' === $view;
			$owner_id             = isset( $options['ownerId'] ) ? absint( $options['ownerId'] ) : absint( $options['owner'] ?? 0 );
			$query                = isset( $options['query'] )
				? trim( (string) $options['query'] )
				: trim( (string) ( $options['search'] ?? '' ) );
			$section_raw          = isset( $options['section'] ) && '' !== trim( (string) $options['section'] )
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

			$empty_index = array(
				'rootPageId'           => 0,
				'configuredRootPageId' => $configured_root_page_id,
				'rootTitle'            => null,
				'isWikiHome'           => false,
				'view'                 => $effective_view,
				'totalPages'           => 0,
				'unreviewedCount'      => 0,
				'countsByStatus'       => array(
					'verified'     => 0,
					'needs_review' => 0,
				),
				'sections'             => array(
					'guides'    => array(),
					'policies'  => array(),
					'decisions' => array(),
				),
				'sectionDefinitions'   => array(),
				'availableSections'    => array(),
				'owners'               => array(),
				'homes'                => $homes,
				'items'                => array(),
				'pagination'           => array(
					'page'       => 1,
					'perPage'    => $per_page,
					'totalItems' => 0,
					'totalPages' => 1,
					'hasMore'    => false,
				),
			);

			if ( $resolved_root_id <= 0 ) {
				return $empty_index;
			}

			$root_post = get_post( $resolved_root_id );
			if ( ! $root_post instanceof WP_Post || ! self::can_read_page( $root_post, $resolved_user_id ) ) {
				return $empty_index;
			}

			$definitions           = self::get_sections_for_home( $resolved_root_id );
			$section_filter        = self::normalize_section_filter( $section_raw, $definitions );
			$is_wiki_home          = self::is_explicit_wiki_home( $root_post );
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

			$all_pages = get_posts(
				array(
					'post_type'      => 'page',
					'post_status'    => array( 'publish', 'private', 'draft', 'pending', 'future' ),
					'posts_per_page' => -1,
					'orderby'        => array(
						'menu_order' => 'ASC',
						'title'      => 'ASC',
					),
					'no_found_rows'  => true,
				)
			);

			$pages_by_id   = array();
			$wiki_home_ids = array();
			foreach ( $all_pages as $candidate ) {
				if ( $candidate instanceof WP_Post ) {
					$cid                 = (int) $candidate->ID;
					$pages_by_id[ $cid ] = $candidate;
					if ( self::is_explicit_wiki_home( $candidate ) || ( $configured_root > 0 && $cid === $configured_root && self::is_eligible_page( $candidate ) ) ) {
						$wiki_home_ids[ $cid ] = true;
					}
				}
			}

			// Step 1: Collect strictly permission-filtered readable members before deriving facets, counts, or pagination.
			// Never cross a restricted ancestor or enter another wiki home's subtree (#492); include a readable nested
			// home itself while keeping its descendants scoped strictly to that nested home.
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

				while ( $parent_id > 0 && ! isset( $visited[ $parent_id ] ) && isset( $pages_by_id[ $parent_id ] ) ) {
					$visited[ $parent_id ] = true;
					$ancestor              = $pages_by_id[ $parent_id ];

					if ( ! self::can_read_page( $ancestor, $resolved_user_id ) ) {
						break;
					}

					$readable_chain[] = self::safe_page_title( $ancestor );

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
				$entry          = self::format_page_entry( $page, $readable_chain, $resolved_user_id, $resolved_root_id, $definitions );

				if ( ! $include_uncategorized && self::SECTION_UNCATEGORIZED === $entry['section'] ) {
					continue;
				}

				$readable_entries[] = $entry;
			}

			// Step 2: Build permission-filtered owner and section facet choices strictly from readable members.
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

				$sec_key = (string) $entry['section'];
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

			$section_definitions = array();
			foreach ( $definitions as $def ) {
				$section_definitions[] = array(
					'key'            => $def['key'],
					'label'          => $def['label'],
					'count'          => (int) ( $section_counts[ $def['key'] ] ?? 0 ),
					'legacyCategory' => $def['legacyCategory'],
				);
			}

			$available_sections = array();
			foreach ( $section_labels as $sec_key => $sec_label ) {
				$available_sections[] = array(
					'key'   => $sec_key,
					'label' => $sec_label,
					'count' => (int) ( $section_counts[ $sec_key ] ?? 0 ),
				);
			}

			// Step 3: Apply active filters (owner, ownedByMe, section, reviewStatus, search query).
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
				if ( '' !== $section_filter && $entry['section'] !== $section_filter ) {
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
								(string) ( $entry['sectionLabel'] ?? '' ),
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

				$filtered_entries[] = $entry;
				$sec_key            = (string) $entry['section'];
				if ( ! isset( $sections[ $sec_key ] ) ) {
					$sections[ $sec_key ] = array();
				}
				$sections[ $sec_key ][] = $entry;

				if ( 'verified' === $entry_status || 'needs_review' === $entry_status ) {
					++$counts[ $entry_status ];
				} else {
					++$unreviewed_count;
				}
			}

			// Step 4: Sort matching readable items deterministically before pagination.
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
				'configuredRootPageId' => $configured_root_page_id,
				'rootTitle'            => self::safe_page_title( $root_post ),
				'isWikiHome'           => $is_wiki_home,
				'view'                 => $effective_view,
				'totalPages'           => $total_items,
				'unreviewedCount'      => $unreviewed_count,
				'countsByStatus'       => $counts,
				'sections'             => $sections,
				'sectionDefinitions'   => $section_definitions,
				'availableSections'    => $available_sections,
				'owners'               => $owners,
				'homes'                => $homes,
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
		 * Persist a wiki review status change after verifying editor capability.
		 *
		 * Validates optional section/category updates against the page's owning handbook
		 * definitions, rejecting invalid or foreign assignments while preserving legacy review validation.
		 *
		 * @param int         $page_id  Page ID.
		 * @param string      $status   'verified' or 'needs_review'.
		 * @param string      $note     Optional review note.
		 * @param int         $user_id  Actor user ID (defaults to current user).
		 * @param string|null $category Optional wiki category or section key update.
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

			$home_ctx        = self::resolve_viewer_wiki_home( $post, $resolved_user_id );
			$section_blocked = $home_ctx['sectionBlocked'];
			$section_home_id = $home_ctx['readableParentHomeId'];
			$definitions     = $section_blocked
				? array()
				: self::get_sections_for_home( $section_home_id );
			$section_update  = null;
			if ( null !== $category ) {
				if ( $section_blocked ) {
					return new WP_Error(
						'forbidden',
						__( 'You are not allowed to change the wiki section for this page.', 'wp-mem' ),
						array( 'status' => 403 )
					);
				}

				$raw_cat = trim( (string) $category );
				if ( '' === $raw_cat ) {
					$section_update = '';
				} else {
					$matched = self::find_section_in_definitions( $raw_cat, $definitions );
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
					if ( $section_home_id > 0 ) {
						update_post_meta( $post->ID, self::META_SECTION_HOME, $section_home_id );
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

			return self::format_page_entry(
				$post,
				array( self::safe_page_title( $post ) ),
				$resolved_user_id,
				$section_home_id,
				$definitions,
				$section_blocked
			);
		}

		/**
		 * Register REST API endpoints for the wiki index, review actions, and wiki root selection.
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
							'sanitize_callback' => 'sanitize_text_field',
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

			$changed = false;
			if ( array_key_exists( self::META_SECTION_HOME, $data['meta'] ) ) {
				unset( $data['meta'][ self::META_SECTION_HOME ] );
				$changed = true;
			}
			if ( array_key_exists( self::META_SECTIONS, $data['meta'] ) ) {
				unset( $data['meta'][ self::META_SECTIONS ] );
				$changed = true;
			}

			if ( array_key_exists( self::META_CATEGORY, $data['meta'] ) ) {
				$home_ctx = self::resolve_viewer_wiki_home( $post );
				if ( $home_ctx['sectionBlocked'] ) {
					unset( $data['meta'][ self::META_CATEGORY ] );
					$changed = true;
				}
			}

			if ( $changed ) {
				$response->set_data( $data );
			}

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

			$post_id  = isset( $prepared_post->ID ) ? absint( $prepared_post->ID ) : 0;
			$existing = $post_id > 0 ? get_post( $post_id ) : null;
			$blocked  = false;

			if ( $existing instanceof WP_Post ) {
				$blocked = self::resolve_viewer_wiki_home( $existing )['sectionBlocked'];
			}

			if ( ! $blocked && isset( $prepared_post->post_parent ) ) {
				$candidate              = new WP_Post( new stdClass() );
				$candidate->ID          = $post_id;
				$candidate->post_type   = 'page';
				$candidate->post_status = isset( $prepared_post->post_status )
					? (string) $prepared_post->post_status
					: ( $existing instanceof WP_Post ? (string) $existing->post_status : 'draft' );
				$candidate->post_parent = absint( $prepared_post->post_parent );
				$blocked                = self::resolve_viewer_wiki_home( $candidate )['sectionBlocked'];
			}

			if ( $blocked ) {
				return new WP_Error(
					'rest_cannot_update',
					__( 'You are not allowed to edit wiki section metadata for this page.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}

			return $prepared_post;
		}

		/**
		 * REST permission callback for updating wiki review state.
		 *
		 * @param WP_REST_Request $request REST request.
		 * @return true|WP_Error
		 */
		public static function rest_can_review_page( WP_REST_Request $request ) {
			if ( ! is_user_logged_in() ) {
				return new WP_Error(
					'rest_not_logged_in',
					__( 'Authentication is required to update wiki review status.', 'wp-mem' ),
					array( 'status' => 401 )
				);
			}

			$page_id = absint( $request->get_param( 'id' ) );
			if ( ! self::can_review_page( $page_id ) ) {
				return new WP_Error(
					'forbidden',
					__( 'You are not allowed to update review status for this page.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}

			return true;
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
		 * REST callback: update a wiki page's review status and return refreshed data.
		 *
		 * @param WP_REST_Request $request REST request.
		 * @return WP_REST_Response|WP_Error
		 */
		public static function rest_set_review_status( WP_REST_Request $request ) {
			$page_id      = absint( $request->get_param( 'id' ) );
			$status       = (string) $request->get_param( 'status' );
			$note         = (string) $request->get_param( 'note' );
			$category     = $request->has_param( 'category' ) ? (string) $request->get_param( 'category' ) : null;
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
					'index' => self::build_index( $root_page_id ),
				)
			);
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
		 * Uses viewer-aware home and ancestor checks so permitted custom handbook sections
		 * render with the correct selection while restricted ancestors or hidden handbooks
		 * never disclose or overwrite section assignments (#497, #498).
		 *
		 * @param WP_Post $post Current page post.
		 */
		public static function render_meta_box( WP_Post $post ) {
			$home_ctx        = self::resolve_viewer_wiki_home( $post );
			$section_blocked = $home_ctx['sectionBlocked'];
			$section_home_id = $home_ctx['readableParentHomeId'];
			$definitions     = $section_blocked
				? array()
				: self::get_sections_for_home( $section_home_id );
			$entry           = self::format_page_entry(
				$post,
				array( self::safe_page_title( $post ) ),
				0,
				$section_home_id,
				$definitions,
				$section_blocked
			);
			$can_review      = $entry['canReview'];

			wp_nonce_field( 'wp_mem_wiki_meta_box', 'wp_mem_wiki_meta_box_nonce' );
			?>
			<div
				class="wp-mem-wiki-metabox"
				data-wp-mem-wiki-metabox
				data-page-id="<?php echo esc_attr( (string) $post->ID ); ?>"
				data-root-page-id="<?php echo esc_attr( (string) $home_ctx['readableHomeId'] ); ?>"
			>
				<?php if ( ! $section_blocked ) : ?>
					<p>
						<label for="wp-mem-wiki-category"><strong><?php esc_html_e( 'Wiki section', 'wp-mem' ); ?></strong></label><br />
						<select
							id="wp-mem-wiki-category"
							name="wp_mem_wiki_category"
							class="widefat"
							<?php disabled( ! $can_review ); ?>
						>
							<option value=""><?php esc_html_e( 'Not in wiki index', 'wp-mem' ); ?></option>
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

			$home_ctx        = self::resolve_viewer_wiki_home( $post );
			$section_blocked = $home_ctx['sectionBlocked'];
			$section_home_id = $home_ctx['readableParentHomeId'];

			if ( ! $section_blocked && array_key_exists( 'wp_mem_wiki_category', $_POST ) ) {
				$definitions  = self::get_sections_for_home( $section_home_id );
				$raw_category = sanitize_text_field( wp_unslash( $_POST['wp_mem_wiki_category'] ) );

				if ( '' === trim( $raw_category ) ) {
					delete_post_meta( $post_id, self::META_CATEGORY );
					delete_post_meta( $post_id, self::META_SECTION_HOME );
				} else {
					$matched = self::find_section_in_definitions( $raw_category, $definitions );
					if ( null !== $matched ) {
						$stored_value = ! empty( $matched['legacyCategory'] ) ? $matched['legacyCategory'] : $matched['key'];
						update_post_meta( $post_id, self::META_CATEGORY, $stored_value );
						if ( $section_home_id > 0 ) {
							update_post_meta( $post_id, self::META_SECTION_HOME, $section_home_id );
						}
					}
				}
			}

			if ( array_key_exists( 'wp_mem_wiki_review_status', $_POST ) ) {
				$next_status = self::sanitize_review_status( sanitize_key( wp_unslash( $_POST['wp_mem_wiki_review_status'] ) ) );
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
					'rootPageId' => self::get_root_page_id(),
					'i18n'       => array(
						'verified'       => __( 'Verified', 'wp-mem' ),
						'needsReview'    => __( 'Needs review', 'wp-mem' ),
						'unreviewed'     => __( 'Unreviewed', 'wp-mem' ),
						'markVerified'   => __( 'Mark verified', 'wp-mem' ),
						'markNeedsReview' => __( 'Needs review', 'wp-mem' ),
						'updated'        => __( 'Review status updated.', 'wp-mem' ),
						'rootUpdated'    => __( 'Wiki root updated.', 'wp-mem' ),
						'forbidden'      => __( 'You do not have permission to update this page.', 'wp-mem' ),
						'error'          => __( 'Could not update wiki review status.', 'wp-mem' ),
						'emptySection'   => __( 'No accessible pages in this section.', 'wp-mem' ),
						'reviewedMeta'   => __( 'Last reviewed by %1$s on %2$s', 'wp-mem' ),
						'notReviewed'    => __( 'Not yet reviewed.', 'wp-mem' ),
						'edit'           => __( 'Edit', 'wp-mem' ),
						'reviewNote'     => __( 'Review note', 'wp-mem' ),
						'reviewNoteFor'  => __( 'for %s', 'wp-mem' ),
						'optionalNote'   => __( 'Optional note', 'wp-mem' ),
						'readOnly'       => __( 'Read only', 'wp-mem' ),
					),
				)
			);
		}

		/**
		 * Handle non-JS admin-post submission to update a page's review status.
		 */
		public static function handle_admin_post_review() {
			check_admin_referer( 'wp_mem_wiki_set_review' );

			$page_id = isset( $_POST['page_id'] ) ? absint( wp_unslash( $_POST['page_id'] ) ) : 0;
			$status  = isset( $_POST['status'] ) ? self::sanitize_review_status( sanitize_key( wp_unslash( $_POST['status'] ) ) ) : '';
			$note    = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';

			$result = self::set_review_status( $page_id, $status, $note );

			$redirect_args = array( 'page' => self::MENU_SLUG );
			if ( is_wp_error( $result ) ) {
				$redirect_args['wp_mem_wiki_error'] = $result->get_error_code();
			} else {
				$redirect_args['wp_mem_wiki_updated'] = '1';
			}

			wp_safe_redirect( add_query_arg( $redirect_args, admin_url( 'edit.php?post_type=page' ) ) );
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
		 * Render the Team Wiki admin screen.
		 */
		public static function render_admin_page() {
			$root_page_id = self::get_root_page_id();
			$index        = self::build_index( $root_page_id );
			$can_set_root = current_user_can( 'edit_pages' );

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
					} elseif ( isset( $_GET['wp_mem_wiki_root_updated'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect notice flag.
						esc_html_e( 'Wiki root updated.', 'wp-mem' );
					} elseif ( isset( $_GET['wp_mem_wiki_error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect notice flag.
						esc_html_e( 'Could not update wiki review status.', 'wp-mem' );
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
									<?php echo esc_html( get_the_title( $candidate ) ); ?>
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
			$index   = self::build_index( $root_id );

			return self::render_index_markup( $index, false );
		}

		/**
		 * Render capability-filtered wiki index HTML (totals, sections, badges, and editor actions).
		 *
		 * @param array $index        Index payload from build_index().
		 * @param bool  $show_actions Whether to render editor review action forms.
		 * @return string
		 */
		public static function render_index_markup( array $index, $show_actions = false ) {
			$section_labels = array(
				'guides'    => __( 'Guides', 'wp-mem' ),
				'policies'  => __( 'Policies', 'wp-mem' ),
				'decisions' => __( 'Decisions', 'wp-mem' ),
			);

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

			<?php foreach ( $section_labels as $section_key => $label ) : ?>
				<section class="wp-mem-wiki-section" data-wp-mem-wiki-section="<?php echo esc_attr( $section_key ); ?>" style="margin-bottom:24px;">
					<h2><?php echo esc_html( $label ); ?></h2>
					<?php if ( empty( $index['sections'][ $section_key ] ) ) : ?>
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
								<?php foreach ( $index['sections'][ $section_key ] as $item ) : ?>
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
													<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-flex;gap:6px;align-items:center;">
														<input type="hidden" name="action" value="wp_mem_wiki_set_review" />
														<input type="hidden" name="page_id" value="<?php echo esc_attr( (string) $item['id'] ); ?>" />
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

			$post = get_post( (int) $post_id );
			if ( ! $post instanceof WP_Post || ! self::can_read_page( $post ) ) {
				echo esc_html__( '—', 'wp-mem' );
				return;
			}

			$home_ctx      = self::resolve_viewer_wiki_home( $post );
			$section_label = '';
			if ( ! $home_ctx['sectionBlocked'] ) {
				$matched = self::resolve_page_section_for_home( (int) $post_id, $home_ctx['readableParentHomeId'] );
				if ( null !== $matched ) {
					$section_label = ! empty( $matched['legacyCategory'] )
						? ucfirst( (string) $matched['legacyCategory'] )
						: (string) $matched['label'];
				}
			}
			$status = self::sanitize_review_status( get_post_meta( $post_id, self::META_REVIEW_STATUS, true ) );

			if ( '' === $section_label && '' === $status ) {
				echo esc_html__( '—', 'wp-mem' );
				return;
			}

			$parts = array();
			if ( '' !== $section_label ) {
				$parts[] = $section_label;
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
