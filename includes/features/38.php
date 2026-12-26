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

			$reviewer_name = null;
			if ( $reviewed_by > 0 ) {
				$reviewer = get_userdata( $reviewed_by );
				if ( $reviewer instanceof WP_User ) {
					$reviewer_name = $reviewer->display_name;
				}
			}

			return array(
				'id'                   => (int) $page->ID,
				'title'                => self::safe_page_title( $page ),
				'url'                  => get_permalink( $page ),
				'editUrl'              => $can_review ? get_edit_post_link( $page->ID, 'raw' ) : null,
				'path'                 => $path,
				'wikiCategory'         => '' !== $category ? $category : null,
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
		 * Return wiki membership and review context for the workspace document reader
		 * without disclosing an inaccessible wiki root.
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
			$root_id          = self::get_root_page_id();
			$root_post        = $root_id > 0 ? get_post( $root_id ) : null;
			$root_readable    = ( $root_post instanceof WP_Post ) && self::can_read_page( $root_post, $resolved_user_id );

			$accessible_root_id    = $root_readable ? (int) $root_post->ID : 0;
			$accessible_root_title = $root_readable ? self::safe_page_title( $root_post ) : null;
			$is_root               = $root_readable && (int) $page->ID === (int) $root_post->ID;

			$category      = self::sanitize_category( get_post_meta( $page->ID, self::META_CATEGORY, true ) );
			$review_status = self::sanitize_review_status( get_post_meta( $page->ID, self::META_REVIEW_STATUS, true ) );

			$under_root = false;
			if ( $root_readable && ! $is_root ) {
				$cursor  = (int) $page->post_parent;
				$visited = array( (int) $page->ID => true );
				while ( $cursor > 0 && ! isset( $visited[ $cursor ] ) ) {
					if ( $cursor === $accessible_root_id ) {
						$under_root = true;
						break;
					}
					$visited[ $cursor ] = true;
					$parent             = get_post( $cursor );
					$cursor             = ( $parent instanceof WP_Post && 'page' === $parent->post_type ) ? (int) $parent->post_parent : 0;
				}
			}

			$in_wiki = $under_root && '' !== $category;

			if ( ! $is_root && ! $in_wiki && '' === $category && '' === $review_status ) {
				return null;
			}

			$entry = self::format_page_entry( $page, array( self::safe_page_title( $page ) ), $resolved_user_id );

			return array(
				'isRoot'               => $is_root,
				'inWiki'               => $in_wiki,
				'rootPageId'           => $accessible_root_id,
				'rootTitle'            => $accessible_root_title,
				'category'             => $entry['wikiCategory'],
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
		 * Build a capability-filtered wiki index under the configured or given root page.
		 *
		 * Applies workspace object-level read checks to the root, entries, ancestor paths,
		 * metadata, and counts before grouping so restricted pages never leak.
		 *
		 * @param int $root_page_id Optional wiki root page ID.
		 * @param int $user_id      Optional viewer user ID.
		 * @return array
		 */
		public static function build_index( $root_page_id = 0, $user_id = 0 ) {
			$resolved_root_id = $root_page_id > 0 ? (int) $root_page_id : self::get_root_page_id();
			$resolved_user_id = $user_id > 0 ? (int) $user_id : get_current_user_id();

			$empty_index = array(
				'rootPageId'     => 0,
				'rootTitle'      => null,
				'totalPages'     => 0,
				'countsByStatus' => array(
					'verified'     => 0,
					'needs_review' => 0,
				),
				'sections'       => array(
					'guides'    => array(),
					'policies'  => array(),
					'decisions' => array(),
				),
			);

			if ( $resolved_root_id <= 0 ) {
				return $empty_index;
			}

			$root_post = get_post( $resolved_root_id );
			if ( ! $root_post instanceof WP_Post || ! self::can_read_page( $root_post, $resolved_user_id ) ) {
				return $empty_index;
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

			$pages_by_id = array();
			foreach ( $all_pages as $candidate ) {
				if ( $candidate instanceof WP_Post ) {
					$pages_by_id[ (int) $candidate->ID ] = $candidate;
				}
			}

			$sections = array(
				'guides'    => array(),
				'policies'  => array(),
				'decisions' => array(),
			);
			$counts   = array(
				'verified'     => 0,
				'needs_review' => 0,
			);
			$total    = 0;

			foreach ( $all_pages as $page ) {
				if ( ! $page instanceof WP_Post || (int) $page->ID === $resolved_root_id ) {
					continue;
				}

				if ( ! self::can_read_page( $page, $resolved_user_id ) ) {
					continue;
				}

				$category = self::sanitize_category( get_post_meta( $page->ID, self::META_CATEGORY, true ) );
				if ( '' === $category || ! isset( self::CATEGORY_TO_SECTION[ $category ] ) ) {
					continue;
				}

				// Confirm ancestry under the wiki root without disclosing titles of unreadable ancestors.
				$readable_chain = array();
				$visited        = array( (int) $page->ID => true );
				$current        = $page;
				$reaches_root   = false;

				while ( $current instanceof WP_Post ) {
					if ( self::can_read_page( $current, $resolved_user_id ) ) {
						$readable_chain[] = self::safe_page_title( $current );
					}

					if ( (int) $current->ID === $resolved_root_id ) {
						$reaches_root = true;
						break;
					}

					$parent_id = (int) $current->post_parent;
					if ( $parent_id <= 0 || isset( $visited[ $parent_id ] ) || ! isset( $pages_by_id[ $parent_id ] ) ) {
						break;
					}

					$visited[ $parent_id ] = true;
					$current               = $pages_by_id[ $parent_id ];
				}

				if ( ! $reaches_root ) {
					continue;
				}

				$readable_chain = array_reverse( $readable_chain );
				$entry          = self::format_page_entry( $page, $readable_chain, $resolved_user_id );
				$section_key    = self::CATEGORY_TO_SECTION[ $category ];

				$sections[ $section_key ][] = $entry;
				++$total;

				if ( 'verified' === $entry['reviewStatus'] || 'needs_review' === $entry['reviewStatus'] ) {
					++$counts[ $entry['reviewStatus'] ];
				}
			}

			return array(
				'rootPageId'     => $resolved_root_id,
				'rootTitle'      => self::safe_page_title( $root_post ),
				'totalPages'     => $total,
				'countsByStatus' => $counts,
				'sections'       => $sections,
			);
		}

		/**
		 * Persist a wiki review status change after verifying editor capability.
		 *
		 * @param int         $page_id    Page ID.
		 * @param string      $status     'verified' or 'needs_review'.
		 * @param string      $note       Optional review note.
		 * @param int         $user_id    Actor user ID (defaults to current user).
		 * @param string|null $category   Optional wiki category update.
		 * @param mixed       $expires_at Optional future expiry deadline (only valid for 'verified'); null/empty for indefinite.
		 * @return array|WP_Error
		 */
		public static function set_review_status( $page_id, $status, $note = '', $user_id = 0, $category = null, $expires_at = null ) {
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

			$now         = function_exists( 'wp_mem_wiki_expiry_now' ) ? wp_mem_wiki_expiry_now() : time();
			$clean_note  = sanitize_textarea_field( (string) $note );
			$reviewed_at = gmdate( 'Y-m-d\TH:i:s\Z', $now );

			update_post_meta( $post->ID, self::META_REVIEW_STATUS, $clean_status );
			update_post_meta( $post->ID, self::META_REVIEWED_BY, $resolved_user_id );
			update_post_meta( $post->ID, self::META_REVIEWED_AT, $reviewed_at );
			update_post_meta( $post->ID, self::META_REVIEW_NOTE, $clean_note );

			if ( function_exists( 'wp_mem_wiki_expiry_apply_review' ) ) {
				wp_mem_wiki_expiry_apply_review( (int) $post->ID, $clean_status, $parsed_deadline );
			}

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
		 * @param WP_Post $post Current page post.
		 */
		public static function render_meta_box( WP_Post $post ) {
			$entry      = self::format_page_entry( $post, array( get_the_title( $post ) ) );
			$can_review = $entry['canReview'];

			wp_nonce_field( 'wp_mem_wiki_meta_box', 'wp_mem_wiki_meta_box_nonce' );
			?>
			<div
				class="wp-mem-wiki-metabox"
				data-wp-mem-wiki-metabox
				data-page-id="<?php echo esc_attr( (string) $post->ID ); ?>"
			>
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

				<p class="description" data-wp-mem-wiki-expiry>
					<?php
					if ( ! empty( $entry['reviewExpired'] ) && ! empty( $entry['reviewExpiresAtLocal'] ) ) {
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
						data-wp-mem-wiki-expiry-input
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

			$category = isset( $_POST['wp_mem_wiki_category'] )
				? self::sanitize_category( sanitize_key( wp_unslash( $_POST['wp_mem_wiki_category'] ) ) )
				: '';

			if ( '' === $category ) {
				delete_post_meta( $post_id, self::META_CATEGORY );
			} else {
				update_post_meta( $post_id, self::META_CATEGORY, $category );
			}

			$raw_next_status = isset( $_POST['wp_mem_wiki_review_status'] )
				? sanitize_key( wp_unslash( $_POST['wp_mem_wiki_review_status'] ) )
				: '';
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
					delete_transient( $error_key );
					delete_post_meta( $post_id, self::META_REVIEW_STATUS );
					delete_post_meta( $post_id, self::META_REVIEWED_BY );
					delete_post_meta( $post_id, self::META_REVIEWED_AT );
					delete_post_meta( $post_id, self::META_REVIEW_NOTE );
					if ( function_exists( 'wp_mem_wiki_expiry_clear_page' ) ) {
						wp_mem_wiki_expiry_clear_page( (int) $post_id );
					}
				}
			} elseif ( $next_status !== $initial_status || $next_note !== $initial_note || $next_expiry !== $initial_expiry ) {
				// Switching an already-verified (or expired-while-open) page to Needs review should
				// succeed without forcing the editor to manually clear a prefilled expiry input,
				// while still rejecting a freshly entered expiry on Needs review.
				$expires_for_review = $next_expiry;
				if ( 'needs_review' === $next_status && ( '' === $next_expiry || $next_expiry === $initial_expiry ) ) {
					$expires_for_review = null;
				}

				$result = self::set_review_status(
					$post_id,
					$next_status,
					$next_note,
					get_current_user_id(),
					null,
					$expires_for_review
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
						'reviewNote'         => __( 'Review note', 'wp-mem' ),
						'reviewNoteFor'      => __( 'for %s', 'wp-mem' ),
						'optionalNote'       => __( 'Optional note', 'wp-mem' ),
						'readOnly'           => __( 'Read only', 'wp-mem' ),
						'expiryLabel'        => __( 'Expiry', 'wp-mem' ),
						'expiryFor'          => __( 'for %1$s (%2$s)', 'wp-mem' ),
						'expiresOn'          => __( 'Expires %s', 'wp-mem' ),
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

			$page_id    = isset( $_POST['page_id'] ) ? absint( wp_unslash( $_POST['page_id'] ) ) : 0;
			$status     = isset( $_POST['status'] ) ? self::sanitize_review_status( sanitize_key( wp_unslash( $_POST['status'] ) ) ) : '';
			$note       = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
			$expires_at = ( 'verified' === $status && isset( $_POST['expires_at'] ) )
				? sanitize_text_field( wp_unslash( $_POST['expires_at'] ) )
				: null;

			$result = self::set_review_status( $page_id, $status, $note, 0, null, $expires_at );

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
											<?php if ( ! empty( $item['reviewExpired'] ) && ! empty( $item['reviewExpiresAtLocal'] ) ) : ?>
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
															data-wp-mem-wiki-expiry-input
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
			$status   = function_exists( 'wp_mem_wiki_expiry_get_page_state' )
				? (string) ( wp_mem_wiki_expiry_get_page_state( (int) $post_id )['effectiveStatus'] ?? '' )
				: self::sanitize_review_status( get_post_meta( $post_id, self::META_REVIEW_STATUS, true ) );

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
