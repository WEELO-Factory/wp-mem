<?php
/**
 * Issue #66: Inline mentions for people, pages, and dates in the block editor.
 *
 * Registers a permission-checked REST suggestion endpoint (without leaking user emails),
 * enqueues the block editor inline mention formats and picker, and resolves stored mentions
 * on display with per-viewer access checks.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'wp_mem_mentions_parse_iso_date' ) ) {
	/**
	 * Validate a canonical YYYY-MM-DD calendar date.
	 *
	 * @param string $value Candidate date string.
	 * @return string|null Validated YYYY-MM-DD string or null.
	 */
	function wp_mem_mentions_parse_iso_date( $value ) {
		if ( ! is_string( $value ) ) {
			return null;
		}

		$trimmed = trim( $value );
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $trimmed, $matches ) ) {
			return null;
		}

		$year  = (int) $matches[1];
		$month = (int) $matches[2];
		$day   = (int) $matches[3];

		if ( ! checkdate( $month, $day, $year ) ) {
			return null;
		}

		return sprintf( '%04d-%02d-%02d', $year, $month, $day );
	}
}

if ( ! function_exists( 'wp_mem_mentions_resolve_date_query' ) ) {
	/**
	 * Convert relative or explicit date query text into an unambiguous YYYY-MM-DD date.
	 *
	 * @param string $query Search query.
	 * @param string $today Reference calendar date in YYYY-MM-DD.
	 * @return string|null Canonical ISO calendar date or null.
	 */
	function wp_mem_mentions_resolve_date_query( $query, $today ) {
		if ( ! is_string( $query ) ) {
			return null;
		}

		$normalized = strtolower( ltrim( trim( $query ), '@' ) );
		if ( '' === $normalized ) {
			return null;
		}

		$explicit = wp_mem_mentions_parse_iso_date( $normalized );
		if ( null !== $explicit ) {
			return $explicit;
		}

		$base_iso = wp_mem_mentions_parse_iso_date( $today );
		if ( null === $base_iso ) {
			$base_iso = wp_date( 'Y-m-d' );
		}

		try {
			$base = new DateTimeImmutable( $base_iso, new DateTimeZone( 'UTC' ) );
		} catch ( Exception $e ) {
			return null;
		}

		if ( 'today' === $normalized ) {
			return $base->format( 'Y-m-d' );
		}
		if ( 'tomorrow' === $normalized ) {
			return $base->modify( '+1 day' )->format( 'Y-m-d' );
		}
		if ( 'yesterday' === $normalized ) {
			return $base->modify( '-1 day' )->format( 'Y-m-d' );
		}
		if ( 'next week' === $normalized ) {
			return $base->modify( '+7 days' )->format( 'Y-m-d' );
		}
		if ( 'last week' === $normalized ) {
			return $base->modify( '-7 days' )->format( 'Y-m-d' );
		}

		if ( preg_match( '/^in\s+(\d{1,3})\s+days?$/', $normalized, $matches ) ) {
			$days = (int) $matches[1];
			return $base->modify( '+' . $days . ' days' )->format( 'Y-m-d' );
		}

		$weekdays = array(
			'sunday'    => 0,
			'monday'    => 1,
			'tuesday'   => 2,
			'wednesday' => 3,
			'thursday'  => 4,
			'friday'    => 5,
			'saturday'  => 6,
		);

		if ( preg_match( '/^next\s+(sunday|monday|tuesday|wednesday|thursday|friday|saturday)$/', $normalized, $matches ) ) {
			$target_day  = $weekdays[ $matches[1] ];
			$current_day = (int) $base->format( 'w' );
			$delta       = ( $target_day - $current_day + 7 ) % 7;
			if ( 0 === $delta ) {
				$delta = 7;
			}
			return $base->modify( '+' . $delta . ' days' )->format( 'Y-m-d' );
		}

		return null;
	}
}

if ( ! function_exists( 'wp_mem_mentions_safe_user_label' ) ) {
	/**
	 * Produce a safe display label for a user without ever leaking their email address.
	 *
	 * @param WP_User $user WordPress user object.
	 * @return string Safe display name.
	 */
	function wp_mem_mentions_safe_user_label( WP_User $user ) {
		$display_name = trim( (string) $user->display_name );
		if ( '' !== $display_name && ! is_email( $display_name ) ) {
			return $display_name;
		}

		$nicename = trim( (string) $user->user_nicename );
		if ( '' !== $nicename && ! is_email( $nicename ) ) {
			return $nicename;
		}

		/* translators: %d: numeric user identifier */
		return sprintf( __( 'Member %d', 'wp-mem' ), (int) $user->ID );
	}
}

if ( ! function_exists( 'wp_mem_mentions_safe_user_handle' ) ) {
	/**
	 * Produce a safe handle slug for a user without leaking email addresses.
	 *
	 * @param WP_User $user WordPress user object.
	 * @return string Safe handle.
	 */
	function wp_mem_mentions_safe_user_handle( WP_User $user ) {
		$nicename = sanitize_title( (string) $user->user_nicename );
		if ( '' !== $nicename && ! is_email( $nicename ) ) {
			return $nicename;
		}

		return 'user-' . (int) $user->ID;
	}
}

if ( ! function_exists( 'wp_mem_mentions_rest_permission_check' ) ) {
	/**
	 * Restrict inline mention search to signed-in users who can edit content.
	 *
	 * @return bool|WP_Error True if permitted, WP_Error otherwise.
	 */
	function wp_mem_mentions_rest_permission_check() {
		if ( ! is_user_logged_in() || ! current_user_can( 'edit_posts' ) ) {
			return new WP_Error(
				'wp_mem_mentions_forbidden',
				__( 'You do not have permission to search inline mentions.', 'wp-mem' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		return true;
	}
}

if ( ! function_exists( 'wp_mem_mentions_rest_suggest' ) ) {
	/**
	 * Handle GET /wp-mem/v1/mentions/suggest requests.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response
	 */
	function wp_mem_mentions_rest_suggest( WP_REST_Request $request ) {
		$raw_query = (string) $request->get_param( 'q' );
		$query     = sanitize_text_field( ltrim( trim( $raw_query ), '@' ) );
		$today     = wp_mem_mentions_parse_iso_date( (string) $request->get_param( 'today' ) );
		if ( null === $today ) {
			$today = wp_date( 'Y-m-d' );
		}

		$limit = (int) $request->get_param( 'limit' );
		if ( $limit < 1 ) {
			$limit = 8;
		} elseif ( $limit > 20 ) {
			$limit = 20;
		}

		$suggestions = array();

		// 1. People: strictly exclude user_email from both search columns and response payload.
		if ( current_user_can( 'edit_posts' ) ) {
			$user_query_args = array(
				'blog_id'        => get_current_blog_id(),
				'number'         => $limit,
				'orderby'        => 'display_name',
				'order'          => 'ASC',
				'capability__in' => array( 'edit_posts' ),
				'fields'         => 'all',
			);

			if ( '' !== $query ) {
				$user_query_args['search']         = '*' . $query . '*';
				$user_query_args['search_columns'] = array( 'display_name', 'user_nicename' );
			}

			/**
			 * Filter WP_User_Query arguments used for inline person mention suggestions.
			 *
			 * @param array  $user_query_args Query arguments.
			 * @param string $query           Sanitized mention query.
			 */
			$user_query_args = apply_filters( 'wp_mem_mention_user_query_args', $user_query_args, $query );
			// Never allow email search even if modified by filters.
			if ( isset( $user_query_args['search_columns'] ) && is_array( $user_query_args['search_columns'] ) ) {
				$user_query_args['search_columns'] = array_values(
					array_diff( $user_query_args['search_columns'], array( 'user_email' ) )
				);
			}

			$user_query = new WP_User_Query( $user_query_args );
			foreach ( (array) $user_query->get_results() as $user ) {
				if ( ! ( $user instanceof WP_User ) ) {
					continue;
				}
				$label  = wp_mem_mentions_safe_user_label( $user );
				$handle = wp_mem_mentions_safe_user_handle( $user );
				$suggestions[] = array(
					'kind'   => 'person',
					'id'     => (int) $user->ID,
					'label'  => $label,
					'value'  => '@' . $handle,
					'handle' => $handle,
					'href'   => esc_url_raw( get_author_posts_url( $user->ID ) ),
				);
			}
		}

		// 2. Pages: query candidate pages and enforce read_post capability per item.
		$post_types = apply_filters( 'wp_mem_mention_post_types', array( 'page' ) );
		$post_query = new WP_Query(
			array(
				'post_type'              => $post_types,
				'post_status'            => array( 'publish', 'private', 'draft', 'pending', 'future' ),
				's'                      => $query,
				'posts_per_page'         => $limit * 3,
				'orderby'                => '' === $query ? 'modified' : 'relevance',
				'order'                  => 'DESC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		$page_count   = 0;
		$lower_query  = function_exists( 'mb_strtolower' ) ? mb_strtolower( $query ) : strtolower( $query );
		foreach ( (array) $post_query->posts as $post ) {
			if ( ! ( $post instanceof WP_Post ) ) {
				continue;
			}
			if ( ! current_user_can( 'read_post', $post->ID ) || post_password_required( $post ) ) {
				continue;
			}

			$title = get_the_title( $post );
			if ( '' !== $lower_query ) {
				$lower_title = function_exists( 'mb_strtolower' ) ? mb_strtolower( $title ) : strtolower( $title );
				$lower_slug  = strtolower( (string) $post->post_name );
				if ( false === strpos( $lower_title, $lower_query ) && false === strpos( $lower_slug, $lower_query ) ) {
					continue;
				}
			}

			$permalink     = get_permalink( $post );
			$suggestions[] = array(
				'kind'  => 'page',
				'id'    => (int) $post->ID,
				'label' => $title,
				'value' => wp_make_link_relative( (string) $permalink ),
				'href'  => esc_url_raw( (string) $permalink ),
			);

			$page_count++;
			if ( $page_count >= $limit ) {
				break;
			}
		}

		// 3. Date: resolve unambiguous calendar date from relative or explicit ISO input.
		$resolved_date = wp_mem_mentions_resolve_date_query( $query, $today );
		if ( null !== $resolved_date ) {
			$suggestions[] = array(
				'kind'  => 'date',
				'id'    => $resolved_date,
				'label' => $resolved_date,
				'value' => $resolved_date,
				'href'  => null,
			);
		}

		return rest_ensure_response(
			array(
				'today'       => $today,
				'suggestions' => $suggestions,
			)
		);
	}
}

if ( ! function_exists( 'wp_mem_mentions_register_rest_routes' ) ) {
	/**
	 * Register REST routes for inline mentions.
	 */
	function wp_mem_mentions_register_rest_routes() {
		register_rest_route(
			'wp-mem/v1',
			'/mentions/suggest',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'wp_mem_mentions_rest_suggest',
				'permission_callback' => 'wp_mem_mentions_rest_permission_check',
				'args'                => array(
					'q'     => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'today' => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'limit' => array(
						'type'              => 'integer',
						'default'           => 8,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}
}

if ( ! function_exists( 'wp_mem_mentions_parse_attributes' ) ) {
	/**
	 * Parse HTML attributes from an opening tag fragment.
	 *
	 * @param string $attr_string Raw attribute substring.
	 * @return array<string,string> Attribute map keyed by lowercase name.
	 */
	function wp_mem_mentions_parse_attributes( $attr_string ) {
		$attrs = array();
		if ( preg_match_all( '/([a-zA-Z0-9:_-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/', $attr_string, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$name           = strtolower( $match[1] );
				$value          = isset( $match[2] ) && '' !== $match[2] ? $match[2] : ( isset( $match[3] ) ? $match[3] : '' );
				$attrs[ $name ] = html_entity_decode( $value, ENT_QUOTES, 'UTF-8' );
			}
		}
		return $attrs;
	}
}

if ( ! function_exists( 'wp_mem_mentions_render_resolved_html' ) ) {
	/**
	 * Resolve inline mention tokens in rendered block HTML for the current viewer.
	 * Masks inaccessible page titles and links while resolving visible people, pages, and dates.
	 *
	 * @param string $html Rendered HTML content.
	 * @return string HTML with viewer-resolved mentions.
	 */
	function wp_mem_mentions_render_resolved_html( $html ) {
		if ( ! is_string( $html ) || false === strpos( $html, 'data-wp-mem-mention-kind' ) ) {
			return $html;
		}

		$pattern = '/<(span|time)\b([^>]*\bdata-wp-mem-mention-kind\s*=\s*(?:"(?:person|page|date)"|\'(?:person|page|date)\')[^>]*)>(.*?)<\/\1>/is';

		$resolved = preg_replace_callback(
			$pattern,
			static function ( $matches ) {
				$attrs = wp_mem_mentions_parse_attributes( $matches[2] );
				$kind  = isset( $attrs['data-wp-mem-mention-kind'] ) ? $attrs['data-wp-mem-mention-kind'] : '';
				$id    = isset( $attrs['data-wp-mem-mention-id'] ) ? $attrs['data-wp-mem-mention-id'] : '';

				if ( ! is_user_logged_in() ) {
					// Keep the author's text without looking up workspace member profiles.
					if ( 'page' !== $kind ) {
						return esc_html( wp_strip_all_tags( $matches[3] ) );
					}

					$page = absint( $id ) ? get_post( absint( $id ) ) : null;
					if ( ! $page || ! is_post_publicly_viewable( $page ) || post_password_required( $page ) ) {
						return esc_html__( 'Restricted page', 'wp-mem' );
					}
					return sprintf( '<a href="%s">%s</a>', esc_url( get_permalink( $page ) ), esc_html( get_the_title( $page ) ) );
				}

				if ( 'person' === $kind ) {
					$user_id = absint( $id );
					$user    = $user_id > 0 ? get_userdata( $user_id ) : false;
					if ( $user instanceof WP_User ) {
						$label = wp_mem_mentions_safe_user_label( $user );
						$href  = get_author_posts_url( $user->ID );
						return sprintf(
							'<a class="wp-mem-mention wp-mem-mention--person" data-wp-mem-mention-kind="person" data-wp-mem-mention-id="%s" href="%s">@%s</a>',
							esc_attr( (string) $user->ID ),
							esc_url( $href ),
							esc_html( $label )
						);
					}

					return sprintf(
						'<span class="wp-mem-mention wp-mem-mention--person wp-mem-mention--restricted" data-wp-mem-mention-kind="person" data-wp-mem-mention-id="%s">%s</span>',
						esc_attr( (string) $user_id ),
						esc_html__( 'Unknown person', 'wp-mem' )
					);
				}

				if ( 'page' === $kind ) {
					$page_id = absint( $id );
					$post    = $page_id > 0 ? get_post( $page_id ) : null;
					$allowed = ( $post instanceof WP_Post )
						&& ! in_array( $post->post_status, array( 'trash', 'auto-draft' ), true )
						&& ! post_password_required( $post )
						&& current_user_can( 'read_post', $post->ID );

					if ( $allowed ) {
						return sprintf(
							'<a class="wp-mem-mention wp-mem-mention--page" data-wp-mem-mention-kind="page" data-wp-mem-mention-id="%s" href="%s">%s</a>',
							esc_attr( (string) $post->ID ),
							esc_url( (string) get_permalink( $post ) ),
							esc_html( get_the_title( $post ) )
						);
					}

					return sprintf(
						'<span class="wp-mem-mention wp-mem-mention--page wp-mem-mention--restricted" data-wp-mem-mention-kind="page" data-wp-mem-mention-id="%s" aria-label="%s">%s</span>',
						esc_attr( (string) $page_id ),
						esc_attr__( 'Restricted page', 'wp-mem' ),
						esc_html__( 'Restricted page', 'wp-mem' )
					);
				}

				if ( 'date' === $kind ) {
					$raw_date = '' !== $id ? $id : ( isset( $attrs['datetime'] ) ? $attrs['datetime'] : '' );
					$iso_date = wp_mem_mentions_parse_iso_date( $raw_date );
					if ( null !== $iso_date ) {
						return sprintf(
							'<time class="wp-mem-mention wp-mem-mention--date" data-wp-mem-mention-kind="date" data-wp-mem-mention-id="%1$s" datetime="%1$s">%2$s</time>',
							esc_attr( $iso_date ),
							esc_html( $iso_date )
						);
					}

					return sprintf(
						'<span class="wp-mem-mention wp-mem-mention--date wp-mem-mention--restricted" data-wp-mem-mention-kind="date">%s</span>',
						esc_html__( 'Invalid date', 'wp-mem' )
					);
				}

				return $matches[0];
			},
			$html
		);

		return is_string( $resolved ) ? $resolved : $html;
	}
}

if ( ! function_exists( 'wp_mem_mentions_filter_render_block' ) ) {
	/**
	 * Filter rendered blocks on display to resolve mentions for the current reader.
	 *
	 * @param string $block_content Rendered block HTML.
	 * @return string Filtered block HTML.
	 */
	function wp_mem_mentions_filter_render_block( $block_content ) {
		if ( is_admin() ) {
			return $block_content;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST && isset( $_GET['context'] ) && 'edit' === $_GET['context'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return $block_content;
		}

		return wp_mem_mentions_render_resolved_html( $block_content );
	}
}

if ( ! function_exists( 'wp_mem_mentions_styles_css' ) ) {
	/**
	 * Minimal shared CSS for inline mention chips and the block editor picker.
	 *
	 * @return string CSS stylesheet string.
	 */
	function wp_mem_mentions_styles_css() {
		return '
.wp-mem-mention,.wp-mem-mention--person,.wp-mem-mention--page,.wp-mem-mention--date{display:inline-flex;align-items:center;gap:0.2em;padding:0.05em 0.35em;border-radius:4px;font-weight:500;text-decoration:none;background:rgba(15,23,42,0.06);color:inherit}
.wp-mem-mention--person{background:rgba(37,99,235,0.1);color:#1d4ed8}
.wp-mem-mention--page{background:rgba(15,118,110,0.1);color:#0f766e}
.wp-mem-mention--date{background:rgba(180,83,9,0.1);color:#b45309;font-variant-numeric:tabular-nums}
.wp-mem-mention--restricted{background:rgba(100,116,139,0.12);color:#475569;font-style:italic}
.wp-mem-mention-popover__content{min-width:260px;max-width:340px;padding:8px}
.wp-mem-mention-popover__list{list-style:none;margin:0;padding:0;max-height:220px;overflow-y:auto}
';
	}
}

if ( ! function_exists( 'wp_mem_mentions_enqueue_editor_assets' ) ) {
	/**
	 * Enqueue the inline mentions script and styles for the block editor.
	 */
	function wp_mem_mentions_enqueue_editor_assets() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		$base_url = defined( 'WP_MEM_URL' ) ? WP_MEM_URL : plugin_dir_url( dirname( __DIR__ ) );
		$base_dir = defined( 'WP_MEM_DIR' ) ? WP_MEM_DIR : plugin_dir_path( dirname( __DIR__ ) );

		$script_rel  = 'assets/features/66.js';
		$script_path = $base_dir . $script_rel;
		$version     = file_exists( $script_path ) ? (string) filemtime( $script_path ) : '1.0.0';

		wp_enqueue_script(
			'wp-mem-inline-mentions',
			$base_url . $script_rel,
			array(
				'wp-rich-text',
				'wp-block-editor',
				'wp-element',
				'wp-components',
				'wp-api-fetch',
				'wp-i18n',
			),
			$version,
			true
		);

		$config = array(
			'restPath' => '/wp-mem/v1/mentions/suggest',
			'today'    => wp_date( 'Y-m-d' ),
		);

		wp_add_inline_script(
			'wp-mem-inline-mentions',
			'window.wpMemMentionsConfig = ' . wp_json_encode( $config ) . ';',
			'before'
		);

		wp_register_style( 'wp-mem-inline-mentions', false, array(), $version );
		wp_enqueue_style( 'wp-mem-inline-mentions' );
		wp_add_inline_style( 'wp-mem-inline-mentions', wp_mem_mentions_styles_css() );
	}
}

if ( ! function_exists( 'wp_mem_mentions_enqueue_frontend_assets' ) ) {
	/**
	 * Enqueue minimal mention chip styles on the frontend.
	 */
	function wp_mem_mentions_enqueue_frontend_assets() {
		if ( ! function_exists( 'wp_mem_is_workspace_request' ) || ! wp_mem_is_workspace_request() ) {
			return;
		}

		wp_register_style( 'wp-mem-inline-mentions-front', false, array(), '1.0.0' );
		wp_enqueue_style( 'wp-mem-inline-mentions-front' );
		wp_add_inline_style( 'wp-mem-inline-mentions-front', wp_mem_mentions_styles_css() );
	}
}

add_action( 'rest_api_init', 'wp_mem_mentions_register_rest_routes' );
add_action( 'enqueue_block_editor_assets', 'wp_mem_mentions_enqueue_editor_assets' );
add_action( 'wp_enqueue_scripts', 'wp_mem_mentions_enqueue_frontend_assets' );
add_filter( 'render_block', 'wp_mem_mentions_filter_render_block', 20 );
