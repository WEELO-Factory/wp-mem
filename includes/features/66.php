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
	function wp_mem_mentions_parse_iso_date( mixed $value ): ?string {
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
	function wp_mem_mentions_resolve_date_query( mixed $query, string $today ): ?string {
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

if ( ! function_exists( 'wp_mem_mentions_partial_date_prefix' ) ) {
	/**
	 * Sanitize a date suggestion query while preserving one trailing space on partial multiword prefixes.
	 *
	 * @param string $raw_no_at Mention query without a leading @.
	 */
	function wp_mem_mentions_partial_date_prefix( string $raw_no_at ): string {
		$raw_no_at = (string) $raw_no_at;
		return sanitize_text_field( rtrim( $raw_no_at, ' ' ) ) . ( preg_match( '/\s$/', $raw_no_at ) ? ' ' : '' );
	}
}

if ( ! function_exists( 'wp_mem_mentions_suggest_dates' ) ) {
	/**
	 * Build unambiguous canonical YYYY-MM-DD date suggestions for exact or partial
	 * relative date queries (including multiword phrases like "next week" and "next monday").
	 *
	 * @param string $query          Raw or sanitized mention query without leading @.
	 * @param string $today          Reference calendar date in YYYY-MM-DD.
	 * @param bool   $include_empty  When true and query is empty, suggest Today and Tomorrow.
	 * @return array<int, array<string, mixed>>
	 */
	function wp_mem_mentions_suggest_dates( string $query, string $today, bool $include_empty = false ): array {
		$raw_lower = strtolower( ltrim( (string) $query, '@' ) );
		$trimmed   = trim( $raw_lower );

		$phrases = array(
			'today'          => __( 'Today', 'wp-mem' ),
			'tomorrow'       => __( 'Tomorrow', 'wp-mem' ),
			'yesterday'      => __( 'Yesterday', 'wp-mem' ),
			'next week'      => __( 'Next week', 'wp-mem' ),
			'last week'      => __( 'Last week', 'wp-mem' ),
			'next monday'    => __( 'Next Monday', 'wp-mem' ),
			'next tuesday'   => __( 'Next Tuesday', 'wp-mem' ),
			'next wednesday' => __( 'Next Wednesday', 'wp-mem' ),
			'next thursday'  => __( 'Next Thursday', 'wp-mem' ),
			'next friday'    => __( 'Next Friday', 'wp-mem' ),
			'next saturday'  => __( 'Next Saturday', 'wp-mem' ),
			'next sunday'    => __( 'Next Sunday', 'wp-mem' ),
		);

		$results = array();
		$seen    = array();
		$push    = static function ( mixed $iso, mixed $hint ) use ( &$results, &$seen ): void {
			if ( null === $iso || '' === $iso ) {
				return ;
			}
			$key = $iso . ':' . $hint;
			if ( isset( $seen[ $key ] ) ) {
				return ;
			}
			$seen[ $key ] = true;
			$results[]    = array(
				'kind'  => 'date',
				'type'  => 'date',
				'id'    => $iso,
				'label' => $iso,
				'value' => $iso,
				'hint'  => $hint,
				'href'  => null,
			);
		};

		if ( '' === $trimmed ) {
			if ( $include_empty ) {
				$push( wp_mem_mentions_resolve_date_query( 'today', $today ), $phrases['today'] );
				$push( wp_mem_mentions_resolve_date_query( 'tomorrow', $today ), $phrases['tomorrow'] );
			}
			return $results;
		}

		$exact = wp_mem_mentions_resolve_date_query( $trimmed, $today );
		if ( null !== $exact ) {
			$hint = isset( $phrases[ $trimmed ] ) ? $phrases[ $trimmed ] : __( 'Date', 'wp-mem' );
			$push( $exact, $hint );
		}

		if ( strlen( $raw_lower ) >= 2 ) {
			foreach ( $phrases as $phrase => $hint ) {
				if ( 0 === strpos( $phrase, $raw_lower ) && $phrase !== $trimmed ) {
					$push( wp_mem_mentions_resolve_date_query( $phrase, $today ), $hint );
				}
			}
		}

		return $results;
	}
}

if ( ! function_exists( 'wp_mem_mentions_can_read_page' ) ) {
	/**
	 * Unified object-level read check for mentioned pages across suggestions,
	 * body rendering, REST, and MCP. Uses wp_mem_sharing_can() when available so
	 * active per-page sharing grants resolve consistently and revocations mask immediately.
	 *
	 * @param WP_Post|int|null $post_or_id Candidate post object or ID.
	 * @param int              $user_id    Viewing user ID (0 for anonymous/public).
	 */
	function wp_mem_mentions_can_read_page( mixed $post_or_id, int $user_id = 0 ): bool {
		$post = $post_or_id instanceof WP_Post ? $post_or_id : get_post( absint( $post_or_id ) );
		if ( ! ( $post instanceof WP_Post ) ) {
			return false;
		}
		if ( in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
			return false;
		}
		if ( ! in_array( $post->post_type, array( 'page', 'post' ), true ) ) {
			return false;
		}
		if ( (int) get_post_meta( (int) $post->ID, '_wp_mem_db', true ) > 0 ) {
			return false;
		}

		$user_id = $user_id > 0 ? absint( $user_id ) : get_current_user_id();
		if ( $user_id <= 0 ) {
			return is_post_publicly_viewable( $post ) && ! post_password_required( $post );
		}

		if ( function_exists( 'wp_mem_sharing_can' ) ) {
			return wp_mem_sharing_can( (int) $post->ID, 'read', $user_id );
		}

		return ! post_password_required( $post ) && user_can( $user_id, 'read_post', (int) $post->ID );
	}
}

if ( ! function_exists( 'wp_mem_mentions_safe_user_label' ) ) {
	/**
	 * Produce a safe display label for a user without ever leaking their email address.
	 *
	 * @return string Safe display name.
	 */
	function wp_mem_mentions_safe_user_label( WP_User $user ): string {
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
	 */
	function wp_mem_mentions_safe_user_handle( WP_User $user ): string {
		$nicename = sanitize_title( (string) $user->user_nicename );
		if ( '' !== $nicename && ! is_email( $nicename ) ) {
			return $nicename;
		}

		return 'user-' . (int) $user->ID;
	}
}

if ( ! function_exists( 'wp_mem_mentions_normalize_scope' ) ) {
	/**
	 * Normalize a mention suggestion scope to body, comment, or note.
	 *
	 * @param mixed  $scope   Raw scope string.
	 * @param string $default Fallback scope.
	 */
	function wp_mem_mentions_normalize_scope( mixed $scope, string $default = 'body' ): string {
		$clean = function_exists( 'sanitize_key' )
			? sanitize_key( (string) $scope )
			: strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) $scope ) );
		if ( in_array( $clean, array( 'body', 'comment', 'note' ), true ) ) {
			return $clean;
		}
		return in_array( $default, array( 'body', 'comment', 'note' ), true ) ? $default : 'body';
	}
}

if ( ! function_exists( 'wp_mem_mentions_query_args_without_email' ) ) {
	/**
	 * Apply mention user-query filters, then drop email from the search columns.
	 *
	 * @param array<string, mixed> $user_query_args Query arguments.
	 * @param string               $query           Sanitized mention query.
	 * @return array<string, mixed>
	 */
	function wp_mem_mentions_query_args_without_email( array $user_query_args, string $query ): array {
		/**
		 * Filter WP_User_Query arguments used for inline person mention suggestions.
		 *
		 * @param array  $user_query_args Query arguments.
		 * @param string $query           Sanitized mention query.
		 */
		$user_query_args = apply_filters( 'wp_mem_mention_user_query_args', $user_query_args, $query );
		if ( isset( $user_query_args['search_columns'] ) && is_array( $user_query_args['search_columns'] ) ) {
			$user_query_args['search_columns'] = array_values(
				array_diff( $user_query_args['search_columns'], array( 'user_email' ) )
			);
		}
		return $user_query_args;
	}
}

if ( ! function_exists( 'wp_mem_mentions_required_caller_level' ) ) {
	/**
	 * Return the document access level required for a caller to request mention suggestions.
	 *
	 * View-only readers cannot author comments, notes, or page body mentions.
	 *
	 * @param string $scope Normalized scope ('body'|'comment'|'note').
	 * @return string 'comment'|'edit'
	 */
	function wp_mem_mentions_required_caller_level( string $scope ): string {
		$scope = wp_mem_mentions_normalize_scope( $scope, 'body' );
		return 'comment' === $scope ? 'comment' : 'edit';
	}
}

if ( ! function_exists( 'wp_mem_mentions_required_candidate_level' ) ) {
	/**
	 * Return the document access level a mentioned user must hold for a given scope.
	 *
	 * @param string $scope Normalized scope ('body'|'comment'|'note').
	 * @return string 'read'|'edit'
	 */
	function wp_mem_mentions_required_candidate_level( string $scope ): string {
		$scope = wp_mem_mentions_normalize_scope( $scope, 'body' );
		return 'note' === $scope ? 'edit' : 'read';
	}
}

if ( ! function_exists( 'wp_mem_mentions_can_suggest' ) ) {
	/**
	 * Shared caller authorization check for mention suggestion endpoints and MCP ability.
	 *
	 * - Page-scoped requests require a valid workspace document (never databases) and
	 *   authorship permission for the scope (`comment` for comments; `edit` for body/notes).
	 * - Global requests (page_id <= 0) require `edit_posts` and are always denied to scoped guests.
	 *
	 * @param int    $page_id Target document ID (0 for global block-editor mode).
	 * @param string $scope   Suggestion scope ('body'|'comment'|'note').
	 * @param int    $user_id Optional user ID (defaults to current user).
	 */
	function wp_mem_mentions_can_suggest( int $page_id, string $scope = 'body', int $user_id = 0 ): bool {
		$user_id = $user_id > 0
			? abs( (int) $user_id )
			: ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );
		if ( $user_id <= 0 ) {
			return false;
		}

		$scope           = wp_mem_mentions_normalize_scope( $scope, 'body' );
		$page_id         = abs( (int) $page_id );
		$is_scoped_guest = function_exists( 'wp_mem_guest_is_scoped_guest' ) && wp_mem_guest_is_scoped_guest( $user_id );

		if ( $page_id > 0 ) {
			if ( function_exists( 'wp_mem_sharing_get_valid_page' ) && ! wp_mem_sharing_get_valid_page( $page_id ) ) {
				return false;
			}
			if ( ! function_exists( 'wp_mem_sharing_can' ) ) {
				return false;
			}
			return wp_mem_sharing_can( $page_id, wp_mem_mentions_required_caller_level( $scope ), $user_id );
		}

		if ( $is_scoped_guest ) {
			return false;
		}

		return function_exists( 'user_can' ) ? user_can( $user_id, 'edit_posts' ) : false;
	}
}

if ( ! function_exists( 'wp_mem_mentions_self_only_person' ) ) {
	/**
	 * Build a self-only person suggestion for a scoped guest so mention endpoints
	 * never enumerate other site accounts.
	 *
	 * @param int    $user_id Current scoped guest user ID.
	 * @param string $query   Sanitized mention search query without leading @.
	 * @return array{id: int, label: string, handle: string, href: string}|null
	 */
	function wp_mem_mentions_self_only_person( int $user_id, string $query = '' ): ?array {
		$user_id = abs( (int) $user_id );
		if ( $user_id <= 0 || ! function_exists( 'get_userdata' ) ) {
			return null;
		}
		$user = get_userdata( $user_id );
		if ( ! ( $user instanceof WP_User ) ) {
			return null;
		}

		$label  = wp_mem_mentions_safe_user_label( $user );
		$handle = wp_mem_mentions_safe_user_handle( $user );
		$clean  = trim( (string) $query );
		if ( '' !== $clean ) {
			$lower_q        = function_exists( 'mb_strtolower' ) ? mb_strtolower( $clean ) : strtolower( $clean );
			$lower_haystack = function_exists( 'mb_strtolower' )
				? mb_strtolower( $label . ' ' . $handle )
				: strtolower( $label . ' ' . $handle );
			if ( false === strpos( $lower_haystack, $lower_q ) ) {
				return null;
			}
		}

		return array(
			'id'     => (int) $user->ID,
			'label'  => $label,
			'handle' => $handle,
			'href'   => function_exists( 'get_author_posts_url' ) ? esc_url_raw( get_author_posts_url( $user->ID ) ) : '',
		);
	}
}

if ( ! function_exists( 'wp_mem_mentions_rest_permission_check' ) ) {
	/**
	 * Restrict inline mention search to signed-in editors or page-scoped authorized users.
	 *
	 * @param WP_REST_Request|null $request Optional REST request.
	 * @return bool|WP_Error True if permitted, WP_Error otherwise.
	 */
	function wp_mem_mentions_rest_permission_check( mixed $request = null ): bool|WP_Error {
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				'wp_mem_mentions_forbidden',
				__( 'You do not have permission to search inline mentions.', 'wp-mem' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$page_id = ( $request instanceof WP_REST_Request ) ? absint( $request->get_param( 'page_id' ) ) : 0;
		$scope   = ( $request instanceof WP_REST_Request )
			? wp_mem_mentions_normalize_scope( $request->get_param( 'scope' ), 'body' )
			: 'body';

		if ( ! wp_mem_mentions_can_suggest( $page_id, $scope, get_current_user_id() ) ) {
			return new WP_Error(
				'wp_mem_mentions_forbidden',
				$page_id > 0
					? __( 'You do not have permission to search inline mentions on this page.', 'wp-mem' )
					: __( 'You do not have permission to search inline mentions.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}
}

if ( ! function_exists( 'wp_mem_mentions_rest_suggest' ) ) {
	
	function wp_mem_mentions_rest_suggest( WP_REST_Request $request ): WP_REST_Response {
		$raw_query  = (string) $request->get_param( 'q' );
		$raw_no_at  = ltrim( $raw_query, '@' );
		$date_query = wp_mem_mentions_partial_date_prefix( $raw_no_at );
		$query      = sanitize_text_field( trim( $raw_no_at ) );
		$today      = wp_mem_mentions_parse_iso_date( (string) $request->get_param( 'today' ) );
		if ( null === $today ) {
			$today = wp_date( 'Y-m-d' );
		}

		$page_id = absint( $request->get_param( 'page_id' ) );
		$scope   = sanitize_key( (string) $request->get_param( 'scope' ) );
		if ( ! in_array( $scope, array( 'body', 'comment', 'note' ), true ) ) {
			$scope = 'body';
		}

		$limit = (int) $request->get_param( 'limit' );
		if ( $limit < 1 ) {
			$limit = 8;
		} elseif ( $limit > 20 ) {
			$limit = 20;
		}

		$user_id     = get_current_user_id();
		$suggestions = array();

		// People: strictly exclude user_email from both search columns and response payload,
		// keep scoped guests self-only, and enforce page/discussion scope eligibility.
		$is_scoped_guest = function_exists( 'wp_mem_guest_is_scoped_guest' ) && wp_mem_guest_is_scoped_guest( $user_id );
		$use_page_scope  = $page_id > 0 && function_exists( 'wp_mem_sharing_can' );
		if ( $is_scoped_guest ) {
			$self_person = wp_mem_mentions_self_only_person( $user_id, $query );
			if ( null !== $self_person ) {
				$suggestions[] = array(
					'kind'   => 'person',
					'id'     => $self_person['id'],
					'label'  => $self_person['label'],
					'value'  => '@' . $self_person['handle'],
					'handle' => $self_person['handle'],
					'href'   => $self_person['href'],
				);
			}
		} elseif ( $use_page_scope || current_user_can( 'edit_posts' ) ) {

			$user_query_args = array(
				'blog_id' => get_current_blog_id(),
				'number'  => $use_page_scope ? max( 40, $limit * 4 ) : $limit,
				'orderby' => 'display_name',
				'order'   => 'ASC',
				'fields'  => 'all',
			);
			if ( ! $use_page_scope ) {
				$user_query_args['capability__in'] = array( 'edit_posts' );
			}

			if ( '' !== $query ) {
				$user_query_args['search']         = '*' . $query . '*';
				$user_query_args['search_columns'] = array( 'display_name', 'user_nicename' );
			}

			$user_query_args = wp_mem_mentions_query_args_without_email( $user_query_args, $query );

			$required_level = wp_mem_mentions_required_candidate_level( $scope );
			$people_count   = 0;
			$user_query     = new WP_User_Query( $user_query_args );
			foreach ( (array) $user_query->get_results() as $user ) {
				if ( ! ( $user instanceof WP_User ) ) {
					continue;
				}
				if ( $use_page_scope && ! wp_mem_sharing_can( $page_id, $required_level, (int) $user->ID ) ) {
					continue;
				}
				$label         = wp_mem_mentions_safe_user_label( $user );
				$handle        = wp_mem_mentions_safe_user_handle( $user );
				$suggestions[] = array(
					'kind'   => 'person',
					'id'     => (int) $user->ID,
					'label'  => $label,
					'value'  => '@' . $handle,
					'handle' => $handle,
					'href'   => esc_url_raw( get_author_posts_url( $user->ID ) ),
				);
				++$people_count;
				if ( $people_count >= $limit ) {
					break;
				}
			}
		}

		// Pages: query candidate pages and enforce unified object-level read check (including grants).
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

		$page_count  = 0;
		$lower_query = function_exists( 'mb_strtolower' ) ? mb_strtolower( $query ) : strtolower( $query );
		foreach ( (array) $post_query->posts as $post ) {
			if ( ! ( $post instanceof WP_Post ) ) {
				continue;
			}
			if ( ! wp_mem_mentions_can_read_page( $post, $user_id ) ) {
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

		// Date: resolve exact and supported multiword prefix dates relative to today.
		foreach ( wp_mem_mentions_suggest_dates( $date_query, $today, false ) as $date_item ) {
			$suggestions[] = array(
				'kind'  => 'date',
				'id'    => $date_item['id'],
				'label' => $date_item['label'],
				'value' => $date_item['value'],
				'hint'  => $date_item['hint'],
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
	function wp_mem_mentions_register_rest_routes(): void {
		register_rest_route(
			'wp-mem/v1',
			'/mentions/suggest',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'wp_mem_mentions_rest_suggest',
				'permission_callback' => 'wp_mem_mentions_rest_permission_check',
				'args'                => array(
					'q'       => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => static function ( mixed $value ): mixed {
							$raw = (string) $value;
							return sanitize_text_field( rtrim( $raw, ' ' ) ) . ( preg_match( '/\s$/', $raw ) ? ' ' : '' );
						},
					),
					'today'   => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'limit'   => array(
						'type'              => 'integer',
						'default'           => 8,
						'sanitize_callback' => 'absint',
					),
					'page_id' => array(
						'type'              => 'integer',
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
					'scope'   => array(
						'type'              => 'string',
						'default'           => 'body',
						'sanitize_callback' => 'sanitize_key',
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
	function wp_mem_mentions_parse_attributes( string $attr_string ): array {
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
	function wp_mem_mentions_render_resolved_html( mixed $html ): mixed {
		if ( ! is_string( $html ) || false === strpos( $html, 'data-wp-mem-mention-kind' ) ) {
			return $html;
		}

		$pattern = '/<(span|time)\b([^>]*\bdata-wp-mem-mention-kind\s*=\s*(?:"(?:person|page|date)"|\'(?:person|page|date)\')[^>]*)>(.*?)<\/\1>/is';

		$resolved = preg_replace_callback(
			$pattern,
			static function ( array $matches ): mixed {
				$attrs = wp_mem_mentions_parse_attributes( $matches[2] );
				$kind  = isset( $attrs['data-wp-mem-mention-kind'] ) ? $attrs['data-wp-mem-mention-kind'] : '';
				$id    = isset( $attrs['data-wp-mem-mention-id'] ) ? $attrs['data-wp-mem-mention-id'] : '';

				if ( ! is_user_logged_in() ) {
					// Keep the author's text without looking up workspace member profiles.
					if ( 'page' !== $kind ) {
						return esc_html( wp_strip_all_tags( $matches[3] ) );
					}

					$page = absint( $id ) ? get_post( absint( $id ) ) : null;
					if ( ! $page || ! wp_mem_mentions_can_read_page( $page, 0 ) ) {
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
					$allowed = ( $post instanceof WP_Post ) && wp_mem_mentions_can_read_page( $post, get_current_user_id() );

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
	 * Rendered HTML is always viewer-specific, including on REST requests with context=edit.
	 *
	 * @param string $block_content Rendered block HTML.
	 * @return string Filtered block HTML.
	 */
	function wp_mem_mentions_filter_render_block( mixed $block_content ): mixed {
		if ( is_admin() ) {
			return $block_content;
		}

		return wp_mem_mentions_render_resolved_html( $block_content );
	}
}

if ( ! function_exists( 'wp_mem_mentions_filter_content' ) ) {
	/**
	 * Filter rendered content (including classic content and wp_trim_excerpt() when do_blocks is unhooked)
	 * so inline mentions are always masked for the current viewer.
	 *
	 * @param string $content Rendered post content.
	 * @return string Filtered post content.
	 */
	function wp_mem_mentions_filter_content( mixed $content ): mixed {
		if ( is_admin() ) {
			return $content;
		}

		return wp_mem_mentions_render_resolved_html( $content );
	}
}

if ( ! function_exists( 'wp_mem_mentions_filter_excerpt' ) ) {
	/**
	 * Filter manual or generated excerpts so inline mentions are masked for the current viewer.
	 *
	 * @param string $excerpt Post excerpt.
	 * @return string Filtered excerpt.
	 */
	function wp_mem_mentions_filter_excerpt( mixed $excerpt ): mixed {
		return wp_mem_mentions_render_resolved_html( $excerpt );
	}
}

if ( ! function_exists( 'wp_mem_mentions_protect_saved_mentions' ) ) {
	/**
	 * Mask stored inline page-mention fallback labels when saving a wider-audience document
	 * so restricted titles are not persisted in post_content or matched by core SQL search.
	 *
	 * Authorized viewers still receive the target's live title at render time via
	 * wp_mem_mentions_render_resolved_html().
	 *
	 * @param array<string, mixed> $data    Slashed post data about to be written.
	 * @param array<string, mixed> $postarr Raw post array.
	 * @return array<string, mixed>
	 */
	function wp_mem_mentions_protect_saved_mentions( mixed $data, array $postarr ): mixed {
		if ( ! is_array( $data ) || ! isset( $data['post_type'], $data['post_content'] ) ) {
			return $data;
		}

		$allowed_types = defined( 'WP_MEM_DOCUMENT_TYPES' ) ? WP_MEM_DOCUMENT_TYPES : array( 'page', 'post', 'wp_mem_record' );
		if ( ! in_array( $data['post_type'], $allowed_types, true ) ) {
			return $data;
		}
		if ( isset( $data['post_status'] ) && in_array( $data['post_status'], array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
			return $data;
		}

		$raw_content = (string) $data['post_content'];
		if ( false === strpos( $raw_content, 'data-wp-mem-mention-kind' ) ) {
			return $data;
		}

		$content           = function_exists( 'wp_unslash' ) ? wp_unslash( $raw_content ) : $raw_content;
		$post_id           = isset( $postarr['ID'] ) ? absint( $postarr['ID'] ) : 0;
		$audience_override = isset( $postarr['meta_input']['_wp_mem_audience'] ) && is_string( $postarr['meta_input']['_wp_mem_audience'] )
			? sanitize_key( $postarr['meta_input']['_wp_mem_audience'] )
			: '';

		$source_snapshot                = new WP_Post( new stdClass() );
		$source_snapshot->ID            = $post_id;
		$source_snapshot->post_type     = (string) $data['post_type'];
		$source_snapshot->post_status   = (string) ( $data['post_status'] ?? 'draft' );
		$source_snapshot->post_password = (string) ( $data['post_password'] ?? '' );
		$source_snapshot->post_author   = (int) ( $data['post_author'] ?? ( function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0 ) );

		$pattern = '/<(span)\b([^>]*\bdata-wp-mem-mention-kind\s*=\s*(?:"page"|\'page\')[^>]*)>(.*?)<\/\1>/is';
		$updated = preg_replace_callback(
			$pattern,
			static function ( array $matches ) use ( $source_snapshot, $audience_override ): mixed {
				$attrs     = wp_mem_mentions_parse_attributes( $matches[2] );
				$target_id = isset( $attrs['data-wp-mem-mention-id'] ) ? absint( $attrs['data-wp-mem-mention-id'] ) : 0;
				$target    = $target_id > 0 && function_exists( 'get_post' ) ? get_post( $target_id ) : null;

				if ( $target instanceof WP_Post ) {
					$is_record = 'wp_mem_record' === $target->post_type
						|| ( function_exists( 'wp_mem_feature_24_is_record' ) && wp_mem_feature_24_is_record( $target ) );
					if ( ! $is_record && 'publish' === $target->post_status && empty( $target->post_password ) ) {
						return $matches[0];
					}
					$wider = function_exists( 'wp_mem_feature_24_source_has_wider_audience' )
						? wp_mem_feature_24_source_has_wider_audience( $source_snapshot, $target, $audience_override )
						: true;
					if ( ! $wider ) {
						return $matches[0];
					}
				} elseif ( 'publish' !== $source_snapshot->post_status && 'internal' !== $audience_override ) {
					return $matches[0];
				}

				return '<' . $matches[1] . $matches[2] . '>' . esc_html__( 'Restricted page', 'wp-mem' ) . '</' . $matches[1] . '>';
			},
			$content
		);

		if ( is_string( $updated ) && $updated !== $content ) {
			$data['post_content'] = function_exists( 'wp_slash' ) ? wp_slash( $updated ) : $updated;
		}

		return $data;
	}
}

if ( ! function_exists( 'wp_mem_mentions_styles_css' ) ) {
	/**
	 * Minimal shared CSS for inline mention chips and the block editor picker.
	 *
	 * @return string CSS stylesheet string.
	 */
	function wp_mem_mentions_styles_css(): string {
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
	function wp_mem_mentions_enqueue_editor_assets(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		$base_url = defined( 'WP_MEM_URL' ) ? WP_MEM_URL : plugin_dir_url( dirname( __DIR__ ) );
		$base_dir = defined( 'WP_MEM_DIR' ) ? WP_MEM_DIR : plugin_dir_path( dirname( __DIR__ ) );

		$script_rel  = 'assets/features/66.js';
		$script_path = $base_dir . $script_rel;
		$version     = file_exists( $script_path ) ? (string) filemtime( $script_path ) : wp_mem_version();

		$deps = array(
			'wp-rich-text',
			'wp-block-editor',
			'wp-element',
			'wp-components',
			'wp-api-fetch',
			'wp-i18n',
		);
		if ( function_exists( 'wp_mem_register_shared_helpers_script' ) && '' !== wp_mem_register_shared_helpers_script() ) {
			$deps[] = 'wp-mem-helpers';
		}

		wp_enqueue_script(
			'wp-mem-inline-mentions',
			$base_url . $script_rel,
			$deps,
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
	function wp_mem_mentions_enqueue_frontend_assets(): void {
		if ( ! function_exists( 'wp_mem_is_workspace_request' ) || ! wp_mem_is_workspace_request() ) {
			return;
		}

		wp_register_style( 'wp-mem-inline-mentions-front', false, array(), wp_mem_version() );
		wp_enqueue_style( 'wp-mem-inline-mentions-front' );
		wp_add_inline_style( 'wp-mem-inline-mentions-front', wp_mem_mentions_styles_css() );
	}
}

if ( ! function_exists( 'wp_mem_mentions_extract_person_ids' ) ) {
	/**
	 * Extract unique mentioned WordPress user IDs from inline mention spans in block HTML.
	 *
	 * @param string $html Raw post_content HTML.
	 * @return int[]
	 */
	function wp_mem_mentions_extract_person_ids( string $html ): array {
		$html = (string) $html;
		if ( '' === $html || false === strpos( $html, 'data-wp-mem-mention-kind' ) ) {
			return array();
		}

		$pattern = '/<(span|time)\b([^>]*\bdata-wp-mem-mention-kind\s*=\s*(?:"person"|\'person\')[^>]*)>/is';
		if ( ! preg_match_all( $pattern, $html, $matches, PREG_SET_ORDER ) ) {
			return array();
		}

		$ids = array();
		foreach ( $matches as $match ) {
			$attrs = wp_mem_mentions_parse_attributes( $match[2] );
			$uid   = absint( $attrs['data-wp-mem-mention-id'] ?? 0 );
			if ( $uid > 0 ) {
				$ids[ $uid ] = $uid;
			}
		}

		return array_values( $ids );
	}
}

if ( ! function_exists( 'wp_mem_mentions_prepare_body_notification' ) ) {
	/**
	 * Build a privacy-safe notification excerpt and page-mention list from saved body HTML
	 * so any private page mentions in the paragraph are tokenized and masked in inbox and email.
	 *
	 * @param string $html Raw post_content HTML.
	 * @return array{content: string, mentions: array<int, array<string, mixed>>}
	 */
	function wp_mem_mentions_prepare_body_notification( string $html ): array {
		$page_mentions = array();
		$tokenized     = preg_replace_callback(
			'/<(span|time)\b([^>]*\bdata-wp-mem-mention-kind\s*=\s*(?:"(?:person|page|date)"|\'(?:person|page|date)\')[^>]*)>(.*?)<\/\1>/is',
			static function ( mixed $m ) use ( &$page_mentions ): mixed {
				$attrs = wp_mem_mentions_parse_attributes( $m[2] );
				$kind  = (string) ( $attrs['data-wp-mem-mention-kind'] ?? '' );
				$id    = (string) ( $attrs['data-wp-mem-mention-id'] ?? '' );
				if ( 'page' === $kind ) {
					$pid = absint( $id );
					if ( $pid > 0 ) {
						$page_mentions[ $pid ] = array(
							'type' => 'page',
							'id'   => $pid,
						);
						return '[[page:' . $pid . ']]';
					}
					return __( 'Private page', 'wp-mem' );
				}
				return wp_strip_all_tags( $m[3] );
			},
			(string) $html
		);

		$plain = wp_strip_all_tags( (string) $tokenized );
		$plain = html_entity_decode( $plain, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$plain = trim( (string) preg_replace( '/\s+/u', ' ', $plain ) );

		return array(
			'content'  => $plain,
			'mentions' => array_values( $page_mentions ),
		);
	}
}

if ( ! function_exists( 'wp_mem_mentions_on_save_post' ) ) {
	/**
	 * Route eligible new inline person mentions in saved document content through
	 * the existing deduplicated discussion notification settings without re-notifying
	 * on repeated saves or notifying ineligible/self accounts.
	 *
	 * @param WP_Post $post    Post object.
	 * @param bool    $update  Whether updating an existing post.
	 */
	function wp_mem_mentions_on_save_post( int $post_id, mixed $post, bool $update ): void {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) || ! ( $post instanceof WP_Post ) ) {
			return;
		}
		$allowed_types = defined( 'WP_MEM_DOCUMENT_TYPES' ) ? WP_MEM_DOCUMENT_TYPES : array( 'page', 'post', 'wp_mem_record' );
		if ( ! in_array( $post->post_type, $allowed_types, true ) ) {
			return;
		}
		if ( in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
			return;
		}

		$actor_id = get_current_user_id();
		if ( $actor_id <= 0 ) {
			return;
		}

		$current_ids = wp_mem_mentions_extract_person_ids( (string) $post->post_content );
		$prev_raw    = get_post_meta( (int) $post_id, '_wp_mem_notified_body_mentions', true );
		$prev_ids    = is_array( $prev_raw ) ? array_values( array_unique( array_filter( array_map( 'absint', $prev_raw ) ) ) ) : array();
		$retained    = array_values( array_intersect( $prev_ids, $current_ids ) );
		$new_ids     = array_values( array_diff( $current_ids, $retained ) );

		$eligible_new = array();
		foreach ( $new_ids as $uid ) {
			if ( $uid <= 0 || $uid === $actor_id ) {
				continue;
			}
			if ( ! get_userdata( $uid ) ) {
				continue;
			}
			if ( function_exists( 'wp_mem_sharing_can' ) && ! wp_mem_sharing_can( (int) $post_id, 'read', $uid ) ) {
				continue;
			}
			$eligible_new[] = $uid;
		}

		$next_notified = array_values( array_unique( array_merge( $retained, $eligible_new ) ) );
		if ( $next_notified !== $prev_ids ) {
			if ( empty( $next_notified ) ) {
				delete_post_meta( (int) $post_id, '_wp_mem_notified_body_mentions' );
			} else {
				update_post_meta( (int) $post_id, '_wp_mem_notified_body_mentions', $next_notified );
			}
		}

		if ( empty( $eligible_new ) || ! function_exists( 'wp_mem_sharing_notify_discussion' ) ) {
			return;
		}

		$prepared = wp_mem_mentions_prepare_body_notification( (string) $post->post_content );
		$revision = function_exists( 'wp_mem_sharing_get_revision' ) ? wp_mem_sharing_get_revision( (int) $post_id ) : time();
		$event_id = 'bm-' . $revision . '-' . substr( md5( implode( ',', $eligible_new ) . '|' . $prepared['content'] ), 0, 8 );

		wp_mem_sharing_notify_discussion(
			$post,
			$actor_id,
			'body',
			'',
			$event_id,
			$prepared['content'],
			$eligible_new,
			array(),
			$prepared['mentions']
		);
	}
}

add_action( 'rest_api_init', 'wp_mem_mentions_register_rest_routes' );
add_action( 'enqueue_block_editor_assets', 'wp_mem_mentions_enqueue_editor_assets' );
add_action( 'wp_enqueue_scripts', 'wp_mem_mentions_enqueue_frontend_assets' );
add_action( 'save_post', 'wp_mem_mentions_on_save_post', 25, 3 );
add_filter( 'wp_insert_post_data', 'wp_mem_mentions_protect_saved_mentions', 25, 2 );
add_filter( 'render_block', 'wp_mem_mentions_filter_render_block', 20 );
add_filter( 'the_content', 'wp_mem_mentions_filter_content', 20 );
add_filter( 'get_the_excerpt', 'wp_mem_mentions_filter_excerpt', 20 );
