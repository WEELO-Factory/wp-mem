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

		const META_HOME          = '_wp_mem_wiki_home';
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

		const CATEGORY_TO_SECTION = array(
			'guide'    => 'guides',
			'policy'   => 'policies',
			'decision' => 'decisions',
		);

		/**
		 * Register all WordPress hooks for the wiki feature.
		 */
		public static function init() {
			add_action( 'init', array( __CLASS__, 'register_meta' ) );
			add_action( 'init', array( __CLASS__, 'register_shortcode' ) );
			add_action( 'rest_api_init', array( __CLASS__, 'register_rest_routes' ) );
			add_action( 'add_meta_boxes', array( __CLASS__, 'register_meta_box' ) );
			add_action( 'save_post_page', array( __CLASS__, 'save_meta_box' ), 10, 2 );
			add_action( 'admin_menu', array( __CLASS__, 'register_admin_page' ) );
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
			add_action( 'admin_post_wp_mem_wiki_set_review', array( __CLASS__, 'handle_admin_post_review' ) );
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

			register_post_meta(
				'page',
				self::META_CATEGORY,
				array(
					'type'              => 'string',
					'single'            => true,
					'default'           => '',
					'show_in_rest'      => $edit_only,
					'sanitize_callback' => array( __CLASS__, 'sanitize_category' ),
					'auth_callback'     => $auth_callback,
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
		 * Sanitize wiki category value.
		 *
		 * @param mixed $value Raw category.
		 * @return string
		 */
		public static function sanitize_category( $value ) {
			$category = is_string( $value ) ? sanitize_key( $value ) : '';
			return in_array( $category, self::VALID_CATEGORIES, true ) ? $category : '';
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
		 * Get the configured wiki root page ID.
		 *
		 * @return int
		 */
		public static function get_root_page_id() {
			return absint( get_option( self::OPTION_ROOT_PAGE_ID, 0 ) );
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
		 * Format review metadata for a single accessible page.
		 *
		 * @param WP_Post $page    Page object.
		 * @param array   $path    Readable ancestor titles from root to page.
		 * @param int     $user_id Viewer user ID.
		 * @return array
		 */
		public static function format_page_entry( WP_Post $page, array $path, $user_id = 0 ) {
			$category      = self::sanitize_category( get_post_meta( $page->ID, self::META_CATEGORY, true ) );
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
				'wikiCategory'   => '' !== $category ? $category : null,
				'reviewStatus'   => '' !== $review_status ? $review_status : null,
				'reviewedBy'     => $reviewed_by > 0 ? $reviewed_by : null,
				'reviewedByName' => $reviewer_name,
				'reviewedAt'     => '' !== $reviewed_at ? $reviewed_at : null,
				'reviewNote'     => '' !== $review_note ? $review_note : null,
				'canReview'      => $can_review,
			);
		}

		/**
		 * Return wiki membership, home status, and review context for the workspace document
		 * reader without disclosing any inaccessible wiki home or ancestor.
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

			$resolved_user_id   = $user_id > 0 ? (int) $user_id : (int) get_current_user_id();
			$is_explicit_home   = self::is_explicit_home( $page );
			$configured_root_id = self::get_root_page_id();
			$is_configured_root = $configured_root_id > 0 && (int) $page->ID === $configured_root_id;
			$is_root            = $is_explicit_home || $is_configured_root;
			$can_manage_home    = self::can_manage_wiki_home( (int) $page->ID, $resolved_user_id );

			$category      = self::sanitize_category( get_post_meta( $page->ID, self::META_CATEGORY, true ) );
			$review_status = self::sanitize_review_status( get_post_meta( $page->ID, self::META_REVIEW_STATUS, true ) );

			$accessible_root_id    = 0;
			$accessible_root_title = null;
			$in_wiki               = false;

			if ( $is_root ) {
				$accessible_root_id    = (int) $page->ID;
				$accessible_root_title = self::safe_page_title( $page );
			} else {
				// Find the nearest ancestor wiki home; if restricted, disclose nothing about it.
				$nearest_home_post = null;
				$cursor            = (int) $page->post_parent;
				$visited           = array( (int) $page->ID => true );
				while ( $cursor > 0 && ! isset( $visited[ $cursor ] ) ) {
					$visited[ $cursor ] = true;
					$parent             = get_post( $cursor );
					if ( ! $parent instanceof WP_Post || ! self::is_eligible_page( $parent ) ) {
						break;
					}
					if ( self::is_explicit_home( $parent ) || ( $configured_root_id > 0 && $cursor === $configured_root_id ) ) {
						$nearest_home_post = $parent;
						break;
					}
					$cursor = (int) $parent->post_parent;
				}

				if ( $nearest_home_post instanceof WP_Post && self::can_read_page( $nearest_home_post, $resolved_user_id ) ) {
					$accessible_root_id    = (int) $nearest_home_post->ID;
					$accessible_root_title = self::safe_page_title( $nearest_home_post );
					if ( self::is_explicit_home( $nearest_home_post ) ) {
						$in_wiki = true;
					} else {
						$in_wiki = '' !== $category;
					}
				}
			}

			if ( ! $is_root && ! $in_wiki && '' === $category && '' === $review_status && ! $can_manage_home ) {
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
				'isHome'            => $is_explicit_home,
				'isLegacyRoot'      => $is_configured_root,
				'inWiki'            => $in_wiki,
				'rootPageId'        => $accessible_root_id,
				'rootTitle'         => $accessible_root_title,
				'canManageHome'     => $can_manage_home,
				'hasEmbeddedIndex'  => self::has_embedded_index( $page, $rendered_html ),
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
		 * @return array
		 */
		public static function build_index( $root_page_id = 0, $user_id = 0 ) {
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

			$is_explicit_home      = self::is_explicit_home( $root_post );
			$include_uncategorized = $is_explicit_home;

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

			$sections     = array(
				'guides'        => array(),
				'policies'      => array(),
				'decisions'     => array(),
				'uncategorized' => array(),
			);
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

				$category = self::sanitize_category( get_post_meta( $page->ID, self::META_CATEGORY, true ) );
				if ( '' !== $category && isset( self::CATEGORY_TO_SECTION[ $category ] ) ) {
					$section_key = self::CATEGORY_TO_SECTION[ $category ];
				} elseif ( $include_uncategorized ) {
					$section_key = 'uncategorized';
				} else {
					continue;
				}

				$entry = self::format_page_entry( $page, $readable_chain, $resolved_user_id );

				$sections[ $section_key ][] = $entry;
				++$total;

				if ( 'verified' === $entry['reviewStatus'] || 'needs_review' === $entry['reviewStatus'] ) {
					++$counts[ $entry['reviewStatus'] ];
				}
			}

			return array(
				'rootPageId'           => $resolved_root_id,
				'configuredRootPageId' => $empty_index['configuredRootPageId'],
				'rootTitle'            => self::safe_page_title( $root_post ),
				'isExplicitHome'       => $is_explicit_home,
				'includeUncategorized' => $include_uncategorized,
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
		 * Persist a wiki review status change after verifying editor capability.
		 *
		 * @param int         $page_id  Page ID.
		 * @param string      $status   'verified' or 'needs_review'.
		 * @param string      $note     Optional review note.
		 * @param int         $user_id  Actor user ID (defaults to current user).
		 * @param string|null $category Optional wiki category update.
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

			$clean_note  = sanitize_textarea_field( (string) $note );
			$reviewed_at = gmdate( 'Y-m-d\TH:i:s\Z' );

			update_post_meta( $post->ID, self::META_REVIEW_STATUS, $clean_status );
			update_post_meta( $post->ID, self::META_REVIEWED_BY, $resolved_user_id );
			update_post_meta( $post->ID, self::META_REVIEWED_AT, $reviewed_at );
			update_post_meta( $post->ID, self::META_REVIEW_NOTE, $clean_note );

			if ( null !== $category ) {
				$clean_category = self::sanitize_category( $category );
				if ( '' === $clean_category ) {
					delete_post_meta( $post->ID, self::META_CATEGORY );
				} else {
					update_post_meta( $post->ID, self::META_CATEGORY, $clean_category );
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

			return self::format_page_entry( $post, array( get_the_title( $post ) ), $resolved_user_id );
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
						return is_user_logged_in();
					},
					'args'                => array(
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
			return rest_ensure_response( self::build_index( $root_page_id ) );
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
					'index' => self::build_index(),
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
		 * @param WP_Post $post Current page post.
		 */
		public static function render_meta_box( WP_Post $post ) {
			$entry           = self::format_page_entry( $post, array( get_the_title( $post ) ) );
			$can_review      = $entry['canReview'];
			$is_home         = self::is_explicit_home( $post );
			$can_manage_home = self::can_manage_wiki_home( (int) $post->ID );

			wp_nonce_field( 'wp_mem_wiki_meta_box', 'wp_mem_wiki_meta_box_nonce' );
			?>
			<div
				class="wp-mem-wiki-metabox"
				data-wp-mem-wiki-metabox
				data-page-id="<?php echo esc_attr( (string) $post->ID ); ?>"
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

				<p>
					<label for="wp-mem-wiki-category"><strong><?php esc_html_e( 'Wiki section', 'wp-mem' ); ?></strong></label><br />
					<select
						id="wp-mem-wiki-category"
						name="wp_mem_wiki_category"
						class="widefat"
						<?php disabled( ! $can_review ); ?>
					>
						<option value=""><?php esc_html_e( 'Not in wiki index', 'wp-mem' ); ?></option>
						<option value="guide" <?php selected( $entry['wikiCategory'], 'guide' ); ?>><?php esc_html_e( 'Guide', 'wp-mem' ); ?></option>
						<option value="policy" <?php selected( $entry['wikiCategory'], 'policy' ); ?>><?php esc_html_e( 'Policy', 'wp-mem' ); ?></option>
						<option value="decision" <?php selected( $entry['wikiCategory'], 'decision' ); ?>><?php esc_html_e( 'Decision', 'wp-mem' ); ?></option>
					</select>
				</p>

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

			$category = isset( $_POST['wp_mem_wiki_category'] )
				? self::sanitize_category( sanitize_key( wp_unslash( $_POST['wp_mem_wiki_category'] ) ) )
				: '';

			if ( '' === $category ) {
				delete_post_meta( $post_id, self::META_CATEGORY );
			} else {
				update_post_meta( $post_id, self::META_CATEGORY, $category );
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
						'verified'       => __( 'Verified', 'wp-mem' ),
						'needsReview'    => __( 'Needs review', 'wp-mem' ),
						'unreviewed'     => __( 'Unreviewed', 'wp-mem' ),
						'markVerified'   => __( 'Mark verified', 'wp-mem' ),
						'markNeedsReview' => __( 'Needs review', 'wp-mem' ),
						'updated'         => __( 'Review status updated.', 'wp-mem' ),
						'rootUpdated'     => __( 'Wiki root updated.', 'wp-mem' ),
						'homeEnabled'     => __( 'Turned into a wiki.', 'wp-mem' ),
						'homeDisabled'    => __( 'Wiki mode removed.', 'wp-mem' ),
						'turnIntoWiki'    => __( 'Turn into wiki', 'wp-mem' ),
						'undoWiki'        => __( 'Undo wiki', 'wp-mem' ),
						'forbidden'       => __( 'You do not have permission to update this page.', 'wp-mem' ),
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
			$index        = self::build_index();
			$root_page_id = $index['configuredRootPageId'];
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
			// The admin view refreshes in place, so retain hidden containers for optional sections.
			$show_uncategorized = ! empty( $index['includeUncategorized'] ) || ! empty( $index['sections']['uncategorized'] );
			$nested_homes       = $index['nestedHomes'] ?? array();
			if ( $show_actions || $show_uncategorized ) {
				$section_labels['uncategorized'] = __( 'Pages', 'wp-mem' );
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

			<?php foreach ( $section_labels as $section_key => $label ) : ?>
				<section class="wp-mem-wiki-section" data-wp-mem-wiki-section="<?php echo esc_attr( $section_key ); ?>" style="margin-bottom:24px;"<?php echo 'uncategorized' === $section_key && ! $show_uncategorized ? ' hidden' : ''; ?>>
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

			if ( ! self::can_read_page( (int) $post_id ) ) {
				echo esc_html__( '—', 'wp-mem' );
				return;
			}

			$category = self::sanitize_category( get_post_meta( $post_id, self::META_CATEGORY, true ) );
			$status   = self::sanitize_review_status( get_post_meta( $post_id, self::META_REVIEW_STATUS, true ) );

			if ( '' === $category && '' === $status ) {
				echo esc_html__( '—', 'wp-mem' );
				return;
			}

			$parts = array();
			if ( '' !== $category ) {
				$parts[] = ucfirst( $category );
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
