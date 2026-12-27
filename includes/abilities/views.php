<?php
/**
 * WordPress Abilities API operations for wp-mem database embeds, views,
 * projections, filters, search, presets and pagination (#43–53, #58).
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

/**
 * Allowed database view layout values.
 *
 * @return string[]
 */
function wp_mem_mcp_views_layouts(): array {
	return array( 'table', 'list', 'grid', 'gallery', 'board', 'calendar' );
}

/**
 * Validate a view or preset identifier safe for REST path segments and lookups.
 *
 * @param string $id Raw identifier.
 * @return bool
 */
function wp_mem_mcp_views_is_safe_id( string $id ): bool {
	return (bool) preg_match( '/^[a-zA-Z0-9_-]{1,64}$/D', $id );
}

/**
 * JSON Schema for a single typed filter rule (#50).
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_views_filter_rule_schema(): array {
	return wp_mem_mcp_object(
		array(
			'field' => wp_mem_mcp_string( 'Database schema field ID.' ),
			'op'    => wp_mem_mcp_string(
				'Typed operator: text(eq,neq,contains,not_contains,is_empty,is_not_empty); boolean(eq,neq,is_empty,is_not_empty); number(eq,neq,gt,gte,lt,lte,is_empty,is_not_empty); date(on,before,after,on_or_before,on_or_after,is_empty,is_not_empty); person(eq,neq,is_me,is_not_me,is_empty,is_not_empty); status(eq,neq,in,not_in,is_empty,is_not_empty); tags/relation(contains,not_contains,is_empty,is_not_empty).',
				array(
					'eq',
					'neq',
					'contains',
					'not_contains',
					'gt',
					'gte',
					'lt',
					'lte',
					'on',
					'before',
					'after',
					'on_or_before',
					'on_or_after',
					'is_me',
					'is_not_me',
					'in',
					'not_in',
					'is_empty',
					'is_not_empty',
				)
			),
			'value' => array(
				'type'        => array( 'string', 'number', 'boolean', 'null', 'array' ),
				'items'       => array( 'type' => array( 'string', 'number' ) ),
				'description' => 'Filter comparison value. Omit or pass empty string for is_empty, is_not_empty, is_me and is_not_me. Pass an array of status strings for op "in" or "not_in".',
			),
		),
		array( 'field', 'op' )
	);
}

/**
 * JSON Schema for a single sort rule (#49).
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_views_sort_rule_schema(): array {
	return wp_mem_mcp_object(
		array(
			'field'     => wp_mem_mcp_string( 'Schema field ID or core sort key (title, createdAt, modifiedAt, id).' ),
			'direction' => wp_mem_mcp_string( 'Sort direction.', array( 'asc', 'desc' ) ),
		),
		array( 'field' )
	);
}

/**
 * JSON Schema for a database schema field definition.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_views_field_schema(): array {
	return array(
		'type'                 => 'object',
		'additionalProperties' => true,
		'properties'           => array(
			'id'                => wp_mem_mcp_string( 'Field identifier.' ),
			'name'              => wp_mem_mcp_string( 'Display label.' ),
			'type'              => wp_mem_mcp_string( 'Field type.', wp_mem_databases_allowed_field_types() ),
			'options'           => wp_mem_mcp_list( wp_mem_mcp_string() ),
			'required'          => array( 'type' => 'boolean' ),
			'default'           => array( 'type' => array( 'string', 'number', 'boolean', 'array', 'null' ) ),
			'targetDb'          => array( 'type' => 'integer', 'minimum' => 0 ),
			'reciprocalFieldId' => wp_mem_mcp_string(),
		),
	);
}

/**
 * JSON Schema for a saved view definition (#49, #52).
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_views_view_schema(): array {
	return wp_mem_mcp_object(
		array(
			'id'              => wp_mem_mcp_string( 'Saved view identifier.' ),
			'name'            => wp_mem_mcp_string( 'View display name.' ),
			'link'            => wp_mem_mcp_string( 'Direct wp-mem workspace URL for opening this saved view.' ),
			'layout'          => wp_mem_mcp_string( 'Configured layout.' ),
			'effectiveLayout' => wp_mem_mcp_string( 'Resolved layout after schema capability checks.' ),
			'visibility'      => wp_mem_mcp_string( 'Visibility scope.', array( 'shared', 'private' ) ),
			'ownerId'         => array( 'type' => 'integer', 'minimum' => 0 ),
			'groupBy'         => wp_mem_mcp_string( 'Optional grouping field ID.' ),
			'statusField'     => wp_mem_mcp_string( 'Active status field ID for board layout.' ),
			'dateField'       => wp_mem_mcp_string( 'Active date field ID for calendar layout.' ),
			'sort'            => wp_mem_mcp_list( wp_mem_mcp_views_sort_rule_schema() ),
			'filters'         => wp_mem_mcp_list( wp_mem_mcp_views_filter_rule_schema() ),
			'visibleFields'   => wp_mem_mcp_list( wp_mem_mcp_string() ),
			'pageSize'        => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100 ),
		),
		array( 'id', 'name', 'layout', 'effectiveLayout', 'visibility', 'ownerId', 'visibleFields', 'pageSize' )
	);
}

/**
 * JSON Schema for a quick filter preset (#51).
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_views_preset_schema(): array {
	return wp_mem_mcp_object(
		array(
			'id'         => wp_mem_mcp_string( 'Preset identifier.' ),
			'name'       => wp_mem_mcp_string( 'Preset display name.' ),
			'visibility' => wp_mem_mcp_string( 'Visibility scope.', array( 'shared', 'private' ) ),
			'ownerId'    => array( 'type' => 'integer', 'minimum' => 0 ),
			'filters'    => wp_mem_mcp_list( wp_mem_mcp_views_filter_rule_schema() ),
		),
		array( 'id', 'name', 'filters' )
	);
}

/**
 * JSON Schema for a queried record row.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_views_record_schema(): array {
	$person_schema = wp_mem_mcp_object(
		array(
			'id'   => array( 'type' => 'integer', 'minimum' => 0 ),
			'name' => wp_mem_mcp_string(),
		),
		array( 'id', 'name' )
	);

	return wp_mem_mcp_object(
		array(
			'id'                => wp_mem_mcp_id( 'Record page ID.' ),
			'dbId'              => wp_mem_mcp_id( 'Source database ID.' ),
			'title'             => wp_mem_mcp_string( 'Record title.' ),
			'link'              => wp_mem_mcp_string( 'Workspace destination URL for this record page.' ),
			'postStatus'        => wp_mem_mcp_string( 'WordPress post status.' ),
			'canEdit'           => array( 'type' => 'boolean' ),
			'fields'            => array( 'type' => 'object', 'additionalProperties' => true ),
			'resolvedRelations' => array(
				'type'                 => 'object',
				'additionalProperties' => wp_mem_mcp_list(
					wp_mem_mcp_object(
						array(
							'id'    => wp_mem_mcp_id(),
							'title' => wp_mem_mcp_string(),
						),
						array( 'id', 'title' )
					)
				),
			),
			'creator'           => $person_schema,
			'lastEditor'        => $person_schema,
			'createdAt'         => wp_mem_mcp_string(),
			'modifiedAt'        => wp_mem_mcp_string(),
			'revision'          => array( 'type' => 'integer', 'minimum' => 1 ),
			'preview'           => wp_mem_mcp_string(),
		),
		array( 'id', 'dbId', 'title', 'link', 'postStatus', 'canEdit', 'fields', 'revision' )
	);
}

/**
 * JSON Schema for pagination metadata (#58).
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_views_pagination_schema(): array {
	return wp_mem_mcp_object(
		array(
			'page'       => array( 'type' => 'integer', 'minimum' => 1 ),
			'perPage'    => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100 ),
			'total'      => array( 'type' => 'integer', 'minimum' => 0 ),
			'totalPages' => array( 'type' => 'integer', 'minimum' => 1 ),
			'hasMore'    => array( 'type' => 'boolean' ),
			'lanes'      => wp_mem_mcp_list(
				wp_mem_mcp_object(
					array(
						'key'        => wp_mem_mcp_string(),
						'page'       => array( 'type' => 'integer', 'minimum' => 1 ),
						'total'      => array( 'type' => 'integer', 'minimum' => 0 ),
						'totalPages' => array( 'type' => 'integer', 'minimum' => 1 ),
					),
					array( 'key', 'page', 'total', 'totalPages' )
				)
			),
		),
		array( 'page', 'perPage', 'total', 'totalPages', 'hasMore', 'lanes' )
	);
}

/**
 * JSON Schema for operatorsByType map (#50).
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_views_operators_schema(): array {
	return array(
		'type'                 => 'object',
		'description'          => 'Supported filter operators keyed by schema field type.',
		'additionalProperties' => wp_mem_mcp_list( wp_mem_mcp_string() ),
	);
}

/**
 * JSON Schema for an embedded database summary in a document (#43, #44).
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_views_embed_schema(): array {
	return wp_mem_mcp_object(
		array(
			'embedIndex'      => array( 'type' => 'integer', 'minimum' => 0 ),
			'blockIndex'      => array( 'type' => 'integer', 'minimum' => 0 ),
			'accessible'      => array( 'type' => 'boolean' ),
			'reason'          => wp_mem_mcp_string( 'Empty when accessible; database_unavailable or view_unavailable when restricted.' ),
			'databaseId'      => array( 'type' => 'integer', 'minimum' => 0 ),
			'databaseTitle'   => wp_mem_mcp_string(),
			'viewId'          => wp_mem_mcp_string(),
			'viewName'        => wp_mem_mcp_string(),
			'layout'          => wp_mem_mcp_string(),
			'effectiveLayout' => wp_mem_mcp_string(),
			'perPage'         => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100 ),
			'visibleFields'   => wp_mem_mcp_list( wp_mem_mcp_string() ),
			'activeView'      => array(
				'type'                 => array( 'object', 'null' ),
				'additionalProperties' => true,
			),
			'records'         => wp_mem_mcp_list( wp_mem_mcp_views_record_schema() ),
			'pagination'      => array(
				'type'                 => array( 'object', 'null' ),
				'additionalProperties' => true,
			),
		),
		array( 'embedIndex', 'blockIndex', 'accessible', 'reason', 'databaseId', 'databaseTitle', 'viewId', 'viewName', 'layout', 'effectiveLayout', 'perPage', 'visibleFields', 'records' )
	);
}

/**
 * Parse post content into non-empty top-level Gutenberg blocks.
 *
 * @param string $content Raw post content.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_mcp_views_parse_blocks( string $content ): array {
	if ( '' === trim( $content ) ) {
		return array();
	}
	$blocks = parse_blocks( $content );
	$clean  = array();
	foreach ( $blocks as $block ) {
		if ( ! is_array( $block ) ) {
			continue;
		}
		if ( null === ( $block['blockName'] ?? null ) && '' === trim( (string) ( $block['innerHTML'] ?? '' ) ) ) {
			continue;
		}
		$clean[] = $block;
	}
	return $clean;
}

/**
 * Serialize a top-level block list back into Gutenberg post content.
 *
 * @param array<int, array<string, mixed>> $blocks Block list.
 * @return string
 */
function wp_mem_mcp_views_serialize_blocks( array $blocks ): string {
	$parts = array();
	foreach ( $blocks as $block ) {
		$parts[] = serialize_block( $block );
	}
	return implode( "\n", $parts );
}

/**
 * Collect all wp-mem/database blocks recursively in document order.
 *
 * @param array<int, array<string, mixed>> $blocks    Parsed blocks.
 * @param array<int, array<string, mixed>> $embeds    Collected embed entries.
 * @param int|null                         $top_index Top-level block index.
 * @return void
 */
function wp_mem_mcp_views_collect_embeds( array $blocks, array &$embeds, ?int $top_index = null ): void {
	foreach ( $blocks as $idx => $block ) {
		$root_idx = null === $top_index ? (int) $idx : $top_index;
		if ( 'wp-mem/database' === ( $block['blockName'] ?? null ) ) {
			$embeds[] = array(
				'embedIndex' => count( $embeds ),
				'blockIndex' => $root_idx,
				'attrs'      => is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array(),
			);
		}
		if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			wp_mem_mcp_views_collect_embeds( $block['innerBlocks'], $embeds, $root_idx );
		}
	}
}

/**
 * Remove a wp-mem/database block at a specific embed index recursively.
 *
 * @param array<int, array<string, mixed>> $blocks      Parsed blocks.
 * @param int                              $target      0-based embed index to remove.
 * @param int                              $seen        Running count of embeds seen.
 * @param array<string, mixed>|null        $removed     Populated with removed block attrs.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_mcp_views_remove_embed_at( array $blocks, int $target, int &$seen, ?array &$removed ): array {
	$next = array();
	foreach ( $blocks as $block ) {
		if ( 'wp-mem/database' === ( $block['blockName'] ?? null ) ) {
			if ( $seen === $target && null === $removed ) {
				$removed = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
				++$seen;
				continue;
			}
			++$seen;
		}
		if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			$before_removed       = null !== $removed;
			$block['innerBlocks'] = wp_mem_mcp_views_remove_embed_at( $block['innerBlocks'], $target, $seen, $removed );
			if ( ! $before_removed && null !== $removed && isset( $block['innerContent'] ) && is_array( $block['innerContent'] ) ) {
				// Remove one null innerBlock placeholder matching the removed child block.
				$placeholder_pos = array_search( null, $block['innerContent'], true );
				if ( false !== $placeholder_pos ) {
					array_splice( $block['innerContent'], $placeholder_pos, 1 );
				}
			}
		}
		$next[] = $block;
	}
	return $next;
}

/**
 * Load a readable workspace document or return 403 WP_Error without disclosing existence.
 *
 * @param int $page_id Document ID.
 * @return WP_Post|WP_Error
 */
function wp_mem_mcp_views_load_page_for_read( int $page_id ) {
	$post = wp_mem_document_get_page( $page_id );
	if ( null === $post || ! wp_mem_document_can_read( $post ) ) {
		return new WP_Error(
			'wp_mem_document_unavailable',
			__( 'This page is not available.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}
	return $post;
}

/**
 * Load an editable workspace document or return 403 WP_Error without disclosing existence.
 *
 * @param int $page_id Document ID.
 * @return WP_Post|WP_Error
 */
function wp_mem_mcp_views_load_page_for_edit( int $page_id ) {
	$post = wp_mem_document_get_page( $page_id );
	if ( null === $post || ! wp_mem_document_can_edit( $post ) ) {
		return new WP_Error(
			'wp_mem_document_forbidden',
			__( 'You do not have permission to edit this page.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}
	return $post;
}

/**
 * Find a saved view by ID in a database's full view list.
 *
 * @param array<int, array<string, mixed>> $all_views All views on the database.
 * @param string                           $view_id   Target view ID.
 * @return array<string, mixed>|null
 */
function wp_mem_mcp_views_find_view( array $all_views, string $view_id ): ?array {
	foreach ( $all_views as $view ) {
		if ( (string) ( $view['id'] ?? '' ) === $view_id ) {
			return $view;
		}
	}
	return null;
}

/**
 * Strictly validate that a viewId exists on the given database and is visible to the current user.
 * Never falls back silently for unknown or other users' private view IDs.
 *
 * @param WP_Post $db      Readable database post.
 * @param string  $view_id Non-empty view ID.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_views_check_view_read( WP_Post $db, string $view_id ) {
	$schema = wp_mem_databases_get_schema( $db->ID );
	return wp_mem_databases_resolve_requested_view( (int) $db->ID, $schema, $view_id );
}

/**
 * Strictly validate that a presetId exists on the given database and is visible to the current user (#51).
 *
 * @param WP_Post $db        Readable database post.
 * @param string  $preset_id Non-empty preset ID.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_views_check_preset_read( WP_Post $db, string $preset_id ) {
	if ( ! wp_mem_mcp_views_is_safe_id( $preset_id ) ) {
		return new WP_Error(
			'invalid_preset_id',
			__( 'Invalid preset identifier.', 'wp-mem' ),
			array( 'status' => 422 )
		);
	}
	$schema = wp_mem_databases_get_schema( $db->ID );
	foreach ( wp_mem_databases_get_all_presets( $db->ID ) as $preset ) {
		if ( ! is_array( $preset ) || (string) ( $preset['id'] ?? '' ) !== $preset_id ) {
			continue;
		}
		if ( 'private' === (string) ( $preset['visibility'] ?? 'shared' ) && (int) ( $preset['ownerId'] ?? 0 ) !== get_current_user_id() ) {
			return new WP_Error(
				'wp_mem_preset_forbidden',
				__( 'You do not have access to this private preset.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
		return wp_mem_databases_format_preset( $preset, $schema );
	}
	return new WP_Error(
		'wp_mem_preset_not_found',
		__( 'Quick filter preset not found in this database.', 'wp-mem' ),
		array( 'status' => 404 )
	);
}

/**
 * Strictly validate typed filter rules and enforce rule count and value typing bounds (#50).
 *
 * @param array<int, mixed>                $raw_filters Raw filter rules.
 * @param array<int, array<string, mixed>> $schema      Database schema.
 * @return array<int, array<string, mixed>>|WP_Error
 */
function wp_mem_mcp_views_validate_filters( array $raw_filters, array $schema ) {
	if ( count( $raw_filters ) > 25 ) {
		return new WP_Error(
			'too_many_filters',
			__( 'Provide at most 25 filter rules.', 'wp-mem' ),
			array( 'status' => 422 )
		);
	}

	foreach ( $raw_filters as $rule ) {
		if ( ! is_array( $rule ) ) {
			return new WP_Error(
				'invalid_filter',
				__( 'Each filter rule must be an object.', 'wp-mem' ),
				array( 'status' => 422 )
			);
		}
	}

	$validated = wp_mem_databases_validate_filters( $raw_filters, $schema );
	if ( is_wp_error( $validated ) ) {
		return $validated;
	}

	$map   = wp_mem_databases_schema_map( $schema );
	$unary = array( 'is_empty', 'is_not_empty', 'is_me', 'is_not_me' );
	$clean = array();

	foreach ( $validated as $rule ) {
		$field_id = (string) $rule['field'];
		$op       = (string) $rule['op'];
		$type     = (string) ( $map[ $field_id ]['type'] ?? 'text' );
		$val      = $rule['value'];

		if ( in_array( $op, $unary, true ) ) {
			$rule['value'] = '';
			$clean[]       = $rule;
			continue;
		}

		if ( in_array( $op, array( 'in', 'not_in' ), true ) ) {
			$list = is_array( $val ) ? $val : array_map( 'trim', explode( ',', (string) $val ) );
			$list = array_values( array_filter( array_map( 'strval', $list ), static fn( $item ) => '' !== $item ) );
			if ( empty( $list ) || count( $list ) > 50 ) {
				return new WP_Error(
					'invalid_filter_value',
					__( 'Status multi-value filter requires between 1 and 50 values.', 'wp-mem' ),
					array( 'status' => 422 )
				);
			}
			$rule['value'] = $list;
			$clean[]       = $rule;
			continue;
		}

		$str_val = is_array( $val ) ? '' : ( is_bool( $val ) ? ( $val ? 'true' : 'false' ) : (string) $val );
		if ( mb_strlen( $str_val ) > 200 ) {
			return new WP_Error(
				'invalid_filter_value',
				__( 'Filter value exceeds maximum length of 200 characters.', 'wp-mem' ),
				array( 'status' => 422 )
			);
		}

		if ( 'date' === $type ) {
			if ( '' === $str_val || ! wp_mem_databases_is_valid_date( $str_val ) ) {
				return new WP_Error(
					'invalid_filter_value',
					__( 'Date filter requires a valid YYYY-MM-DD date.', 'wp-mem' ),
					array( 'status' => 422 )
				);
			}
		} elseif ( 'number' === $type ) {
			if ( '' === $str_val || ! is_numeric( $str_val ) || ! is_finite( (float) $str_val ) ) {
				return new WP_Error(
					'invalid_filter_value',
					__( 'Number filter requires a finite numeric value.', 'wp-mem' ),
					array( 'status' => 422 )
				);
			}
		} elseif ( 'boolean' === $type ) {
			if ( ! in_array( strtolower( $str_val ), array( 'true', 'false', '1', '0' ), true ) ) {
				return new WP_Error(
					'invalid_filter_value',
					__( 'Boolean filter requires true or false.', 'wp-mem' ),
					array( 'status' => 422 )
				);
			}
			$rule['value'] = in_array( strtolower( $str_val ), array( 'true', '1' ), true );
		} elseif ( 'person' === $type || 'relation' === $type ) {
			if ( ! ctype_digit( $str_val ) || (int) $str_val <= 0 ) {
				return new WP_Error(
					'invalid_filter_value',
					sprintf( __( '%s filter requires a positive numeric ID.', 'wp-mem' ), ucfirst( $type ) ),
					array( 'status' => 422 )
				);
			}
			$rule['value'] = (string) (int) $str_val;
		}

		$clean[] = $rule;
	}

	return $clean;
}

/**
 * Strictly validate sort rules (#49).
 *
 * @param array<int, mixed>                $raw_sort Sort rules.
 * @param array<int, array<string, mixed>> $schema   Database schema.
 * @return array<int, array<string, string>>|WP_Error
 */
function wp_mem_mcp_views_validate_sort( array $raw_sort, array $schema ) {
	if ( count( $raw_sort ) > 12 ) {
		return new WP_Error(
			'invalid_sort',
			__( 'Choose at most 12 sort fields.', 'wp-mem' ),
			array( 'status' => 422 )
		);
	}
	foreach ( $raw_sort as $rule ) {
		if ( ! is_array( $rule ) || '' === trim( (string) ( $rule['field'] ?? '' ) ) ) {
			return new WP_Error(
				'invalid_sort_field',
				__( 'Each sort rule must specify a field.', 'wp-mem' ),
				array( 'status' => 422 )
			);
		}
		if ( isset( $rule['direction'] ) && ! in_array( strtolower( (string) $rule['direction'] ), array( 'asc', 'desc' ), true ) ) {
			return new WP_Error(
				'invalid_sort_direction',
				__( 'Sort direction must be asc or desc.', 'wp-mem' ),
				array( 'status' => 422 )
			);
		}
	}
	return wp_mem_databases_validate_sort( $raw_sort, $schema );
}

/**
 * Validate board lane cursor map bounds (#58).
 *
 * @param array<mixed, mixed> $raw_lanes Lane page cursors.
 * @return array<string, int>|WP_Error
 */
function wp_mem_mcp_views_validate_lane_pages( array $raw_lanes ) {
	if ( count( $raw_lanes ) > 50 ) {
		return new WP_Error(
			'invalid_lane_pages',
			__( 'Provide at most 50 lane cursors.', 'wp-mem' ),
			array( 'status' => 422 )
		);
	}
	$clean = array();
	foreach ( $raw_lanes as $lane_key => $page_num ) {
		if ( ! is_scalar( $page_num ) || is_bool( $page_num ) || ! ctype_digit( (string) $page_num ) ) {
			return new WP_Error(
				'invalid_lane_pages',
				__( 'Each lane page must be a positive integer.', 'wp-mem' ),
				array( 'status' => 422 )
			);
		}
		$page_int = (int) $page_num;
		if ( $page_int < 1 || $page_int > 10000 ) {
			return new WP_Error(
				'invalid_lane_pages',
				__( 'Lane page must be between 1 and 10000.', 'wp-mem' ),
				array( 'status' => 422 )
			);
		}
		$clean[ (string) $lane_key ] = $page_int;
	}
	return $clean;
}

/**
 * Normalize a saved view array to match the strict output schema.
 *
 * @param array<string, mixed>             $view   Raw view array.
 * @param array<int, array<string, mixed>> $schema Database schema.
 * @return array<string, mixed>
 */
function wp_mem_mcp_views_normalize_view( array $view, array $schema, int $db_id = 0 ): array {
	$layout  = (string) ( $view['layout'] ?? 'table' );
	$view_id = (string) ( $view['id'] ?? '' );
	$link    = $db_id > 0 ? wp_mem_databases_view_link( $db_id, $view_id ) : (string) ( $view['link'] ?? '' );
	return array(
		'id'              => $view_id,
		'name'            => (string) ( $view['name'] ?? '' ),
		'link'            => $link,
		'layout'          => $layout,
		'effectiveLayout' => (string) ( $view['effectiveLayout'] ?? wp_mem_databases_resolve_layout( $layout, $schema ) ),
		'visibility'      => 'private' === (string) ( $view['visibility'] ?? 'shared' ) ? 'private' : 'shared',
		'ownerId'         => max( 0, (int) ( $view['ownerId'] ?? 0 ) ),
		'groupBy'         => (string) ( $view['groupBy'] ?? '' ),
		'statusField'     => (string) ( $view['statusField'] ?? '' ),
		'dateField'       => (string) ( $view['dateField'] ?? '' ),
		'sort'            => is_array( $view['sort'] ?? null ) ? array_values( $view['sort'] ) : array(),
		'filters'         => is_array( $view['filters'] ?? null ) ? array_values( $view['filters'] ) : array(),
		'visibleFields'   => is_array( $view['visibleFields'] ?? null ) ? array_values( array_map( 'strval', $view['visibleFields'] ) ) : array(),
		'pageSize'        => max( 1, min( 100, (int) ( $view['pageSize'] ?? 25 ) ) ),
	);
}

/**
 * Normalize a list of saved views.
 *
 * @param array<int, array<string, mixed>> $views  Views list.
 * @param array<int, array<string, mixed>> $schema Database schema.
 * @param int                              $db_id  Optional database ID for workspace links.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_mcp_views_normalize_views( array $views, array $schema, int $db_id = 0 ): array {
	$out = array();
	foreach ( $views as $view ) {
		if ( is_array( $view ) ) {
			$out[] = wp_mem_mcp_views_normalize_view( $view, $schema, $db_id );
		}
	}
	return $out;
}

/**
 * Enrich queried records with workspace page destination links and ensure clean typing.
 *
 * @param array<int, array<string, mixed>> $records Raw queried records.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_mcp_views_format_records( array $records ): array {
	$base = wp_mem_entry_workspace_url() . '#/read/';
	$out  = array();
	foreach ( $records as $rec ) {
		if ( ! is_array( $rec ) ) {
			continue;
		}
		$rec_id = (int) ( $rec['id'] ?? 0 );
		$out[]  = array(
			'id'                => $rec_id,
			'dbId'              => (int) ( $rec['dbId'] ?? 0 ),
			'title'             => (string) ( $rec['title'] ?? '' ),
			'link'              => $base . $rec_id,
			'postStatus'        => (string) ( $rec['postStatus'] ?? 'draft' ),
			'canEdit'           => (bool) ( $rec['canEdit'] ?? false ),
			'fields'            => is_array( $rec['fields'] ?? null ) ? $rec['fields'] : array(),
			'resolvedRelations' => is_array( $rec['resolvedRelations'] ?? null ) ? $rec['resolvedRelations'] : array(),
			'creator'           => array(
				'id'   => max( 0, (int) ( $rec['creator']['id'] ?? 0 ) ),
				'name' => (string) ( $rec['creator']['name'] ?? '' ),
			),
			'lastEditor'        => array(
				'id'   => max( 0, (int) ( $rec['lastEditor']['id'] ?? 0 ) ),
				'name' => (string) ( $rec['lastEditor']['name'] ?? '' ),
			),
			'createdAt'         => (string) ( $rec['createdAt'] ?? '' ),
			'modifiedAt'        => (string) ( $rec['modifiedAt'] ?? '' ),
			'revision'          => max( 1, (int) ( $rec['revision'] ?? 1 ) ),
			'preview'           => (string) ( $rec['preview'] ?? '' ),
		);
	}
	return $out;
}

/**
 * Group ordered records by a schema field (#49).
 *
 * @param array<int, array<string, mixed>>    $records    Formatted records.
 * @param string                              $group_by   Field ID.
 * @param array<string, array<string, mixed>> $schema_map Schema map.
 * @param array<int, array<string, mixed>>    $people     People directory.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_mcp_views_build_groups( array $records, string $group_by, array $schema_map, array $people ): array {
	if ( '' === $group_by || ! isset( $schema_map[ $group_by ] ) ) {
		return array();
	}
	$field      = $schema_map[ $group_by ];
	$type       = (string) ( $field['type'] ?? 'text' );
	$people_map = array();
	foreach ( $people as $person ) {
		if ( is_array( $person ) && isset( $person['id'] ) ) {
			$people_map[ (int) $person['id'] ] = (string) ( $person['name'] ?? '' );
		}
	}

	$groups = array();
	foreach ( $records as $rec ) {
		$val   = $rec['fields'][ $group_by ] ?? null;
		$key   = '';
		$label = __( 'Unassigned', 'wp-mem' );

		if ( 'boolean' === $type ) {
			if ( true === $val ) {
				$key   = 'true';
				$label = __( 'Yes', 'wp-mem' );
			} elseif ( false === $val ) {
				$key   = 'false';
				$label = __( 'No', 'wp-mem' );
			}
		} elseif ( 'person' === $type ) {
			$uid = is_numeric( $val ) ? (int) $val : 0;
			if ( $uid > 0 ) {
				$key = (string) $uid;
				if ( isset( $people_map[ $uid ] ) && '' !== $people_map[ $uid ] ) {
					$label = $people_map[ $uid ];
				} else {
					$user  = get_userdata( $uid );
					$label = $user && '' !== (string) $user->display_name
						? (string) $user->display_name
						: sprintf( __( 'User #%d', 'wp-mem' ), $uid );
				}
			}
		} elseif ( 'tags' === $type ) {
			if ( is_array( $val ) && ! empty( $val ) ) {
				$key   = implode( ', ', array_map( 'strval', $val ) );
				$label = $key;
			}
		} elseif ( 'relation' === $type ) {
			$rels = $rec['resolvedRelations'][ $group_by ] ?? array();
			if ( is_array( $rels ) && ! empty( $rels ) ) {
				$ids   = array_map( static fn( $item ) => (int) ( $item['id'] ?? 0 ), $rels );
				$names = array_map( static fn( $item ) => (string) ( $item['title'] ?? '' ), $rels );
				$key   = implode( ',', $ids );
				$label = implode( ', ', $names );
			}
		} elseif ( null !== $val && '' !== (string) $val ) {
			$key   = (string) $val;
			$label = $key;
		}

		if ( ! isset( $groups[ $key ] ) ) {
			$groups[ $key ] = array(
				'key'       => $key,
				'label'     => $label,
				'count'     => 0,
				'recordIds' => array(),
			);
		}
		++$groups[ $key ]['count'];
		$groups[ $key ]['recordIds'][] = (int) $rec['id'];
	}

	return array_values( $groups );
}

/**
 * Build layout-specific projection structure for table, list, grid, board or calendar (#45–49, #58).
 *
 * @param string                              $layout      Effective layout.
 * @param array<string, mixed>                $active_view Normalized active view.
 * @param array<string, array<string, mixed>> $schema_map  Schema map.
 * @param array<int, array<string, mixed>>    $records     Formatted records.
 * @param array<string, mixed>                $pagination  Pagination data.
 * @param array<int, array<string, mixed>>    $people      People directory.
 * @param string                              $month       Requested calendar month (YYYY-MM) or empty.
 * @return array<string, mixed>
 */
function wp_mem_mcp_views_build_projection(
	string $layout,
	array $active_view,
	array $schema_map,
	array $records,
	array $pagination,
	array $people,
	string $month
): array {
	$group_by   = (string) ( $active_view['groupBy'] ?? '' );
	$projection = array(
		'layout'      => $layout,
		'groupBy'     => $group_by,
		'groups'      => array(),
		'statusField' => '',
		'lanes'       => array(),
		'dateField'   => '',
		'month'       => '',
		'windowStart' => '',
		'windowEnd'   => '',
		'days'        => array(),
		'undated'     => null,
	);

	if ( 'board' === $layout ) {
		$status_field              = (string) ( $active_view['statusField'] ?? '' );
		$projection['statusField'] = $status_field;
		$lane_meta                 = is_array( $pagination['lanes'] ?? null ) ? $pagination['lanes'] : array();
		$known_keys                = array();
		foreach ( $lane_meta as $lane ) {
			$known_keys[ (string) ( $lane['key'] ?? '' ) ] = true;
		}
		$lane_record_ids = array();
		foreach ( $records as $rec ) {
			$raw = (string) ( $rec['fields'][ $status_field ] ?? '' );
			$key = isset( $known_keys[ $raw ] ) ? $raw : '';
			if ( ! isset( $lane_record_ids[ $key ] ) ) {
				$lane_record_ids[ $key ] = array();
			}
			$lane_record_ids[ $key ][] = (int) $rec['id'];
		}
		foreach ( $lane_meta as $lane ) {
			$key                    = (string) ( $lane['key'] ?? '' );
			$page_num               = max( 1, (int) ( $lane['page'] ?? 1 ) );
			$total_pages            = max( 1, (int) ( $lane['totalPages'] ?? 1 ) );
			$projection['lanes'][] = array(
				'key'          => $key,
				'label'        => '' === $key ? __( 'Unassigned', 'wp-mem' ) : $key,
				'isUnassigned' => '' === $key,
				'page'         => $page_num,
				'total'        => max( 0, (int) ( $lane['total'] ?? 0 ) ),
				'totalPages'   => $total_pages,
				'hasMore'      => $page_num < $total_pages,
				'recordIds'    => $lane_record_ids[ $key ] ?? array(),
			);
		}
		return $projection;
	}

	if ( 'calendar' === $layout ) {
		$date_field               = (string) ( $active_view['dateField'] ?? '' );
		$effective_month          = '' !== $month ? $month : gmdate( 'Y-m' );
		$first                    = new DateTimeImmutable( $effective_month . '-01', new DateTimeZone( 'UTC' ) );
		$last                     = $first->modify( 'last day of this month' );
		$window_start             = $first->modify( '-' . $first->format( 'w' ) . ' days' )->format( 'Y-m-d' );
		$window_end               = $last->modify( '+' . ( 6 - (int) $last->format( 'w' ) ) . ' days' )->format( 'Y-m-d' );
		$projection['dateField']  = $date_field;
		$projection['month']      = $effective_month;
		$projection['windowStart'] = $window_start;
		$projection['windowEnd']  = $window_end;

		$by_date     = array();
		$undated_ids = array();
		foreach ( $records as $rec ) {
			$raw = (string) ( $rec['fields'][ $date_field ] ?? '' );
			if ( wp_mem_databases_is_valid_date( $raw ) ) {
				if ( ! isset( $by_date[ $raw ] ) ) {
					$by_date[ $raw ] = array();
				}
				$by_date[ $raw ][] = (int) $rec['id'];
			} else {
				$undated_ids[] = (int) $rec['id'];
			}
		}
		ksort( $by_date );
		foreach ( $by_date as $iso => $ids ) {
			$projection['days'][] = array(
				'date'      => $iso,
				'inMonth'   => 0 === strpos( $iso, $effective_month . '-' ),
				'recordIds' => $ids,
			);
		}
		$undated_lane          = $pagination['lanes'][0] ?? array(
			'page'       => 1,
			'total'      => count( $undated_ids ),
			'totalPages' => 1,
		);
		$u_page                = max( 1, (int) ( $undated_lane['page'] ?? 1 ) );
		$u_pages               = max( 1, (int) ( $undated_lane['totalPages'] ?? 1 ) );
		$projection['undated'] = array(
			'recordIds'  => $undated_ids,
			'page'       => $u_page,
			'total'      => max( 0, (int) ( $undated_lane['total'] ?? count( $undated_ids ) ) ),
			'totalPages' => $u_pages,
			'hasMore'    => $u_page < $u_pages,
		);
		return $projection;
	}

	if ( '' !== $group_by ) {
		$projection['groups'] = wp_mem_mcp_views_build_groups( $records, $group_by, $schema_map, $people );
	}
	return $projection;
}

/**
 * Describe one embedded wp-mem/database block for the current viewer without leaking restricted targets (#43, #44).
 *
 * @param array<string, mixed> $entry           Collected block entry.
 * @param bool                 $include_records Whether to execute the live view query.
 * @return array<string, mixed>
 */
function wp_mem_mcp_views_describe_embed( array $entry, bool $include_records ): array {
	$norm        = wp_mem_databases_normalize_embed_attributes( is_array( $entry['attrs'] ?? null ) ? $entry['attrs'] : array() );
	$db_id       = $norm['databaseId'];
	$view_id     = $norm['viewId'];
	$layout      = $norm['layout'];
	$per_page    = $norm['perPage'];
	$embed_index = (int) ( $entry['embedIndex'] ?? 0 );
	$block_index = (int) ( $entry['blockIndex'] ?? 0 );

	$restricted = array(
		'embedIndex'      => $embed_index,
		'blockIndex'      => $block_index,
		'accessible'      => false,
		'reason'          => 'database_unavailable',
		'databaseId'      => 0,
		'databaseTitle'   => '',
		'viewId'          => '',
		'viewName'        => '',
		'layout'          => '',
		'effectiveLayout' => '',
		'perPage'         => $per_page,
		'visibleFields'   => array(),
		'activeView'      => null,
		'records'         => array(),
		'pagination'      => null,
	);

	if ( $db_id <= 0 ) {
		return $restricted;
	}

	$db = get_post( $db_id );
	if ( ! ( $db instanceof WP_Post ) || 'wp_mem_db' !== $db->post_type || ! wp_mem_databases_can_read_post( $db ) ) {
		return $restricted;
	}

	$schema   = wp_mem_databases_get_schema( $db->ID );
	$db_title = '' !== $db->post_title ? (string) $db->post_title : __( 'Untitled database', 'wp-mem' );

	if ( '' !== $view_id ) {
		$checked_view = wp_mem_mcp_views_check_view_read( $db, $view_id );
		if ( is_wp_error( $checked_view ) ) {
			$restricted['reason']        = 'view_unavailable';
			$restricted['databaseId']    = (int) $db->ID;
			$restricted['databaseTitle'] = $db_title;
			return $restricted;
		}
		$resolved_view = wp_mem_mcp_views_normalize_view( $checked_view, $schema, (int) $db->ID );
	} else {
		$visible       = wp_mem_databases_visible_views_for_user( wp_mem_databases_get_all_views( $db->ID, $schema ) );
		$default_id    = (string) get_post_meta( $db->ID, '_wp_mem_db_default_view', true );
		$picked        = wp_mem_mcp_views_find_view( $visible, $default_id ) ?? ( $visible[0] ?? array() );
		$resolved_view = wp_mem_mcp_views_normalize_view( $picked, $schema, (int) $db->ID );
	}

	$eff_layout = '' !== $layout
		? wp_mem_databases_resolve_layout( $layout, $schema )
		: (string) $resolved_view['effectiveLayout'];
	$resolved_view['effectiveLayout'] = $eff_layout;

	$records    = array();
	$pagination = null;
	if ( $include_records ) {
		$query = wp_mem_databases_execute_view_query(
			$db,
			array(
				'viewId'  => $view_id,
				'layout'  => $layout,
				'page'    => 1,
				'perPage' => $per_page,
			)
		);
		if ( is_wp_error( $query ) ) {
			$restricted['reason']        = 'view_unavailable';
			$restricted['databaseId']    = (int) $db->ID;
			$restricted['databaseTitle'] = $db_title;
			return $restricted;
		}
		$resolved_view                    = wp_mem_mcp_views_normalize_view( $query['activeView'], $schema, (int) $db->ID );
		$resolved_view['effectiveLayout'] = $eff_layout;
		$records                          = wp_mem_mcp_views_format_records( $query['records'] );
		$pagination                       = $query['pagination'];
	}

	return array(
		'embedIndex'      => $embed_index,
		'blockIndex'      => $block_index,
		'accessible'      => true,
		'reason'          => '',
		'databaseId'      => (int) $db->ID,
		'databaseTitle'   => $db_title,
		'viewId'          => (string) $resolved_view['id'],
		'viewName'        => (string) $resolved_view['name'],
		'layout'          => '' !== $layout ? $layout : (string) $resolved_view['layout'],
		'effectiveLayout' => $eff_layout,
		'perPage'         => $per_page,
		'visibleFields'   => $resolved_view['visibleFields'],
		'activeView'      => $resolved_view,
		'records'         => $records,
		'pagination'      => $pagination,
	);
}

// -----------------------------------------------------------------------------
// Permission callbacks
// -----------------------------------------------------------------------------

/**
 * Permission callback for embedding a database in a page (#43, #44).
 *
 * @param array<string, mixed> $input Input parameters.
 * @return bool|WP_Error
 */
function wp_mem_mcp_views_can_embed_database( array $input ) {
	$page_id = (int) ( $input['pageId'] ?? 0 );
	$db_id   = (int) ( $input['databaseId'] ?? 0 );
	if ( $page_id <= 0 || $db_id <= 0 ) {
		return true;
	}
	$page = wp_mem_mcp_views_load_page_for_edit( $page_id );
	if ( is_wp_error( $page ) ) {
		return $page;
	}
	$db = wp_mem_databases_load_db_or_error( $db_id, 'read' );
	if ( is_wp_error( $db ) ) {
		return 403 === (int) ( $db->get_error_data()['status'] ?? 0 ) ? $db : true;
	}
	$view_id = (string) ( $input['viewId'] ?? '' );
	if ( '' !== $view_id && wp_mem_mcp_views_is_safe_id( $view_id ) ) {
		$checked = wp_mem_mcp_views_check_view_read( $db, $view_id );
		if ( is_wp_error( $checked ) && 403 === (int) ( $checked->get_error_data()['status'] ?? 0 ) ) {
			return $checked;
		}
	}
	return true;
}

/**
 * Permission callback for reading embedded databases on a page (#43, #44).
 *
 * @param array<string, mixed> $input Input parameters.
 * @return bool|WP_Error
 */
function wp_mem_mcp_views_can_read_page( array $input ) {
	$page_id = (int) ( $input['pageId'] ?? 0 );
	if ( $page_id <= 0 ) {
		return true;
	}
	$page = wp_mem_mcp_views_load_page_for_read( $page_id );
	return is_wp_error( $page ) ? $page : true;
}

/**
 * Permission callback for removing an embedded database block from a page (#43, #44).
 *
 * @param array<string, mixed> $input Input parameters.
 * @return bool|WP_Error
 */
function wp_mem_mcp_views_can_edit_page( array $input ) {
	$page_id = (int) ( $input['pageId'] ?? 0 );
	if ( $page_id <= 0 ) {
		return true;
	}
	$page = wp_mem_mcp_views_load_page_for_edit( $page_id );
	return is_wp_error( $page ) ? $page : true;
}

/**
 * Permission callback for read-only database view/preset access.
 *
 * @param array<string, mixed> $input Input parameters.
 * @return bool|WP_Error
 */
function wp_mem_mcp_views_can_read_db( array $input ) {
	$db_id = (int) ( $input['databaseId'] ?? 0 );
	if ( $db_id <= 0 ) {
		return true;
	}
	$db = wp_mem_databases_load_db_or_error( $db_id, 'read' );
	if ( is_wp_error( $db ) ) {
		return 403 === (int) ( $db->get_error_data()['status'] ?? 0 ) ? $db : true;
	}
	$view_id = (string) ( $input['viewId'] ?? '' );
	if ( '' !== $view_id && wp_mem_mcp_views_is_safe_id( $view_id ) ) {
		$checked = wp_mem_mcp_views_check_view_read( $db, $view_id );
		if ( is_wp_error( $checked ) && 403 === (int) ( $checked->get_error_data()['status'] ?? 0 ) ) {
			return $checked;
		}
	}
	$preset_id = (string) ( $input['presetId'] ?? '' );
	if ( '' !== $preset_id && wp_mem_mcp_views_is_safe_id( $preset_id ) ) {
		$checked_preset = wp_mem_mcp_views_check_preset_read( $db, $preset_id );
		if ( is_wp_error( $checked_preset ) && 403 === (int) ( $checked_preset->get_error_data()['status'] ?? 0 ) ) {
			return $checked_preset;
		}
	}
	return true;
}

/**
 * Permission callback for creating a quick filter preset (#51).
 * Readers may create private presets; shared presets require edit access.
 *
 * @param array<string, mixed> $input Input parameters.
 * @return bool|WP_Error
 */
function wp_mem_mcp_views_can_create_preset( array $input ) {
	$db_id = (int) ( $input['databaseId'] ?? 0 );
	if ( $db_id <= 0 ) {
		return true;
	}
	$db = wp_mem_databases_load_db_or_error( $db_id, 'read' );
	if ( is_wp_error( $db ) ) {
		return 403 === (int) ( $db->get_error_data()['status'] ?? 0 ) ? $db : true;
	}
	$visibility = (string) ( $input['visibility'] ?? 'shared' );
	if ( 'private' !== $visibility && ! wp_mem_databases_can_edit_post( $db ) ) {
		return new WP_Error(
			'wp_mem_preset_forbidden',
			__( 'Only editors may create shared quick filters.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}
	return true;
}

/**
 * Permission callback for updating or deleting a quick filter preset (#51).
 *
 * @param array<string, mixed> $input Input parameters.
 * @return bool|WP_Error
 */
function wp_mem_mcp_views_can_mutate_preset( array $input ) {
	$db_id = (int) ( $input['databaseId'] ?? 0 );
	if ( $db_id <= 0 ) {
		return true;
	}
	$db = wp_mem_databases_load_db_or_error( $db_id, 'read' );
	if ( is_wp_error( $db ) ) {
		return 403 === (int) ( $db->get_error_data()['status'] ?? 0 ) ? $db : true;
	}
	$preset_id = (string) ( $input['presetId'] ?? '' );
	if ( '' === $preset_id || ! wp_mem_mcp_views_is_safe_id( $preset_id ) ) {
		return true;
	}
	$preset = null;
	foreach ( wp_mem_databases_get_all_presets( $db->ID ) as $candidate ) {
		if ( is_array( $candidate ) && (string) ( $candidate['id'] ?? '' ) === $preset_id ) {
			$preset = $candidate;
			break;
		}
	}
	if ( null === $preset ) {
		return true;
	}
	$is_priv  = 'private' === (string) ( $preset['visibility'] ?? 'shared' );
	$owner_id = (int) ( $preset['ownerId'] ?? 0 );
	$uid      = get_current_user_id();
	if ( $is_priv ) {
		if ( $owner_id !== $uid ) {
			return new WP_Error(
				'wp_mem_preset_forbidden',
				__( 'You do not have access to this private preset.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
		if ( 'shared' === (string) ( $input['visibility'] ?? '' ) && ! wp_mem_databases_can_edit_post( $db ) ) {
			return new WP_Error(
				'wp_mem_preset_forbidden',
				__( 'Only a database editor can share a preset.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
	} elseif ( ! wp_mem_databases_can_edit_post( $db ) ) {
		return new WP_Error(
			'wp_mem_preset_forbidden',
			__( 'You do not have permission to modify this shared preset.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	} elseif ( 'private' === (string) ( $input['visibility'] ?? '' ) && ( $owner_id <= 0 || $owner_id !== $uid ) ) {
		return new WP_Error(
			'wp_mem_preset_forbidden',
			__( 'Only the owner can make this preset private.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}
	return true;
}

/**
 * Permission callback for editing a database (presets management).
 *
 * @param array<string, mixed> $input Input parameters.
 * @return bool|WP_Error
 */
function wp_mem_mcp_views_can_edit_db( array $input ) {
	$db_id = (int) ( $input['databaseId'] ?? 0 );
	if ( $db_id <= 0 ) {
		return true;
	}
	$db = wp_mem_databases_load_db_or_error( $db_id, 'edit' );
	if ( is_wp_error( $db ) ) {
		return 403 === (int) ( $db->get_error_data()['status'] ?? 0 ) ? $db : true;
	}
	return true;
}

/**
 * Permission callback for creating a saved view (#49).
 * Readers may create private views; shared views and defaultViewId require edit access.
 *
 * @param array<string, mixed> $input Input parameters.
 * @return bool|WP_Error
 */
function wp_mem_mcp_views_can_create_view( array $input ) {
	$db_id = (int) ( $input['databaseId'] ?? 0 );
	if ( $db_id <= 0 ) {
		return true;
	}
	$db = wp_mem_databases_load_db_or_error( $db_id, 'read' );
	if ( is_wp_error( $db ) ) {
		return 403 === (int) ( $db->get_error_data()['status'] ?? 0 ) ? $db : true;
	}
	$visibility = (string) ( $input['visibility'] ?? 'shared' );
	if ( ( 'private' !== $visibility || ! empty( $input['setAsDefault'] ) ) && ! wp_mem_databases_can_edit_post( $db ) ) {
		return new WP_Error(
			'wp_mem_view_forbidden',
			__( 'Only editors may create shared views.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}
	return true;
}

/**
 * Permission callback for updating or deleting a saved view (#49, #52).
 *
 * @param array<string, mixed> $input Input parameters.
 * @return bool|WP_Error
 */
function wp_mem_mcp_views_can_mutate_view( array $input ) {
	$db_id = (int) ( $input['databaseId'] ?? 0 );
	if ( $db_id <= 0 ) {
		return true;
	}
	$db = wp_mem_databases_load_db_or_error( $db_id, 'read' );
	if ( is_wp_error( $db ) ) {
		return 403 === (int) ( $db->get_error_data()['status'] ?? 0 ) ? $db : true;
	}
	$view_id = (string) ( $input['viewId'] ?? '' );
	if ( '' === $view_id || ! wp_mem_mcp_views_is_safe_id( $view_id ) ) {
		return true;
	}
	$schema = wp_mem_databases_get_schema( $db->ID );
	$view   = wp_mem_mcp_views_find_view( wp_mem_databases_get_all_views( $db->ID, $schema ), $view_id );
	if ( null === $view ) {
		return true;
	}
	$is_priv = 'private' === (string) ( $view['visibility'] ?? 'shared' );
	if ( $is_priv ) {
		if ( (int) ( $view['ownerId'] ?? 0 ) !== get_current_user_id() ) {
			return new WP_Error(
				'wp_mem_view_forbidden',
				__( 'You do not have access to this private view.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
		if ( 'shared' === (string) ( $input['visibility'] ?? '' ) && ! wp_mem_databases_can_edit_post( $db ) ) {
			return new WP_Error(
				'wp_mem_view_forbidden',
				__( 'Only a database editor can share a view.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
	} elseif ( ! wp_mem_databases_can_edit_post( $db ) ) {
		return new WP_Error(
			'wp_mem_view_forbidden',
			__( 'You do not have permission to modify this shared view.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	} elseif ( 'private' === (string) ( $input['visibility'] ?? '' ) && (int) ( $view['ownerId'] ?? 0 ) !== get_current_user_id() ) {
		return new WP_Error(
			'wp_mem_view_forbidden',
			__( 'Only the owner can make this view private.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}
	if ( ! empty( $input['setAsDefault'] ) && ! wp_mem_databases_can_edit_post( $db ) ) {
		return new WP_Error(
			'wp_mem_view_forbidden',
			__( 'Only a database editor can change the default view.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}
	return true;
}

// -----------------------------------------------------------------------------
// Execute callbacks
// -----------------------------------------------------------------------------

/**
 * Repair an unavailable view without removing its block. Resolve the old view
 * server-side so callers never need the ID of an inaccessible saved view.
 */
function wp_mem_mcp_views_repair_embed( WP_Post $page, array $input, string $next_view_id ) {
	if ( '' === $next_view_id || isset( $input['position'] ) || isset( $input['perPage'] ) || isset( $input['layout'] ) ) {
		return new WP_Error( 'invalid_embed_repair', __( 'Select a replacement view and omit insertion settings.', 'wp-mem' ), array( 'status' => 422 ) );
	}

	$index = (int) $input['replaceEmbedIndex'];
	$raw   = array();
	wp_mem_mcp_views_collect_embeds( wp_mem_mcp_views_parse_blocks( $page->post_content ), $raw );
	$entry = $raw[ $index ] ?? null;
	$db_id = (int) $input['databaseId'];
	if ( ! $entry || (int) ( $entry['attrs']['databaseId'] ?? 0 ) !== $db_id ) {
		return new WP_Error( 'wp_mem_embed_not_found', __( 'Matching embedded database block not found on this page.', 'wp-mem' ), array( 'status' => 404 ) );
	}
	$current = wp_mem_mcp_views_describe_embed( $entry, false );
	if ( 'view_unavailable' !== $current['reason'] ) {
		return new WP_Error( 'wp_mem_embed_changed', __( 'This block no longer needs a replacement view. List the embedded databases again.', 'wp-mem' ), array( 'status' => 409 ) );
	}

	// The editor route counts only blocks with the same database and previous view.
	$previous   = trim( (string) ( $entry['attrs']['viewId'] ?? '' ) );
	$occurrence = 0;
	foreach ( array_slice( $raw, 0, $index ) as $before ) {
		if ( (int) ( $before['attrs']['databaseId'] ?? 0 ) === $db_id && trim( (string) ( $before['attrs']['viewId'] ?? '' ) ) === $previous ) {
			++$occurrence;
		}
	}
	$result = wp_mem_mcp_request(
		'PATCH',
		'/documents/' . $page->ID . '/embed',
		array(
			'databaseId'     => $db_id,
			'previousViewId' => $previous,
			'occurrence'     => $occurrence,
			'viewId'         => $next_view_id,
		)
	);
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	$list = wp_mem_mcp_views_exec_list_embedded_databases( array( 'pageId' => $page->ID, 'includeRecords' => false ) );
	if ( is_wp_error( $list ) ) {
		return $list;
	}
	return $list + array(
		'blockIndex' => $entry['blockIndex'],
		'embedIndex' => $index,
		'embed'      => $list['embeds'][ $index ],
	);
}

/**
 * Execute callback for embed-database (#43, #44).
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_views_exec_embed_database( array $input ) {
	$page_id = (int) ( $input['pageId'] ?? 0 );
	$db_id   = (int) ( $input['databaseId'] ?? 0 );
	$page    = wp_mem_mcp_views_load_page_for_edit( $page_id );
	if ( is_wp_error( $page ) ) {
		return $page;
	}
	$db = wp_mem_databases_load_db_or_error( $db_id, 'read' );
	if ( is_wp_error( $db ) ) {
		return $db;
	}

	$view_id = trim( (string) ( $input['viewId'] ?? '' ) );
	if ( '' !== $view_id ) {
		$checked_view = wp_mem_mcp_views_check_view_read( $db, $view_id );
		if ( is_wp_error( $checked_view ) ) {
			return $checked_view;
		}
	}

	if ( array_key_exists( 'replaceEmbedIndex', $input ) ) {
		return wp_mem_mcp_views_repair_embed( $page, $input, $view_id );
	}

	$layout = strtolower( trim( (string) ( $input['layout'] ?? '' ) ) );
	if ( '' !== $layout && ! in_array( $layout, wp_mem_mcp_views_layouts(), true ) ) {
		return new WP_Error(
			'invalid_layout',
			__( 'Unsupported database view layout.', 'wp-mem' ),
			array( 'status' => 422 )
		);
	}

	$per_page = null;
	if ( array_key_exists( 'perPage', $input ) ) {
		$per_page = (int) $input['perPage'];
		if ( $per_page < 1 || $per_page > 100 ) {
			return new WP_Error(
				'invalid_per_page',
				__( 'Rows per page must be between 1 and 100.', 'wp-mem' ),
				array( 'status' => 422 )
			);
		}
	}

	$blocks = wp_mem_mcp_views_parse_blocks( (string) $page->post_content );
	$count  = count( $blocks );
	$pos    = $count;
	if ( array_key_exists( 'position', $input ) ) {
		$pos = (int) $input['position'];
		if ( $pos < 0 || $pos > $count ) {
			return new WP_Error(
				'invalid_position',
				sprintf( __( 'Block position must be between 0 and %d.', 'wp-mem' ), $count ),
				array( 'status' => 422 )
			);
		}
	}

	$attrs = array( 'databaseId' => $db_id );
	if ( '' !== $view_id ) {
		$attrs['viewId'] = $view_id;
	}
	if ( '' !== $layout ) {
		$attrs['layout'] = $layout;
	}
	if ( null !== $per_page ) {
		$attrs['perPage'] = $per_page;
	}

	$new_block = array(
		'blockName'    => 'wp-mem/database',
		'attrs'        => $attrs,
		'innerBlocks'  => array(),
		'innerHTML'    => '',
		'innerContent' => array(),
	);
	array_splice( $blocks, $pos, 0, array( $new_block ) );
	$next_content = wp_mem_mcp_views_serialize_blocks( $blocks );

	$saved = wp_mem_mcp_request(
		'POST',
		'/document/' . $page_id,
		array( 'content' => $next_content )
	);
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}

	$fresh  = get_post( $page_id );
	$parsed = wp_mem_mcp_views_parse_blocks( $fresh instanceof WP_Post ? (string) $fresh->post_content : $next_content );
	$raw    = array();
	wp_mem_mcp_views_collect_embeds( $parsed, $raw );

	$embeds       = array();
	$inserted     = null;
	$embed_index  = 0;
	foreach ( $raw as $entry ) {
		$desc     = wp_mem_mcp_views_describe_embed( $entry, false );
		$embeds[] = $desc;
		if ( (int) $entry['blockIndex'] === $pos ) {
			$inserted    = $desc;
			$embed_index = (int) $entry['embedIndex'];
		}
	}
	if ( null === $inserted && ! empty( $embeds ) ) {
		$inserted    = end( $embeds );
		$embed_index = (int) $inserted['embedIndex'];
	}

	return array(
		'pageId'     => $page_id,
		'blockIndex' => $pos,
		'embedIndex' => $embed_index,
		'embed'      => $inserted,
		'embeds'     => $embeds,
	);
}

/**
 * Execute callback for list-embedded-databases (#43, #44).
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_views_exec_list_embedded_databases( array $input ) {
	$page_id = (int) ( $input['pageId'] ?? 0 );
	$page    = wp_mem_mcp_views_load_page_for_read( $page_id );
	if ( is_wp_error( $page ) ) {
		return $page;
	}

	$include_records = array_key_exists( 'includeRecords', $input ) ? (bool) $input['includeRecords'] : true;
	$blocks          = wp_mem_mcp_views_parse_blocks( (string) $page->post_content );
	$raw             = array();
	wp_mem_mcp_views_collect_embeds( $blocks, $raw );

	$embeds = array();
	foreach ( $raw as $entry ) {
		$embeds[] = wp_mem_mcp_views_describe_embed( $entry, $include_records );
	}

	return array(
		'pageId' => $page_id,
		'embeds' => $embeds,
	);
}

/**
 * Execute callback for remove-embedded-database (#43, #44).
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_views_exec_remove_embedded_database( array $input ) {
	$page_id = (int) ( $input['pageId'] ?? 0 );
	$page    = wp_mem_mcp_views_load_page_for_edit( $page_id );
	if ( is_wp_error( $page ) ) {
		return $page;
	}

	$has_index = array_key_exists( 'embedIndex', $input );
	$has_db    = array_key_exists( 'databaseId', $input );
	if ( ! $has_index && ! $has_db ) {
		return new WP_Error(
			'missing_embed_selector',
			__( 'Specify embedIndex or databaseId to identify which embedded database block to remove.', 'wp-mem' ),
			array( 'status' => 422 )
		);
	}

	$blocks = wp_mem_mcp_views_parse_blocks( (string) $page->post_content );
	$raw    = array();
	wp_mem_mcp_views_collect_embeds( $blocks, $raw );

	$target_idx = -1;
	$filter_db  = $has_db ? (int) $input['databaseId'] : 0;
	$filter_vid = array_key_exists( 'viewId', $input ) ? (string) $input['viewId'] : null;

	if ( $has_index ) {
		$req_idx = (int) $input['embedIndex'];
		if ( isset( $raw[ $req_idx ] ) ) {
			$attrs = $raw[ $req_idx ]['attrs'];
			if ( $filter_db > 0 && (int) ( $attrs['databaseId'] ?? 0 ) !== $filter_db ) {
				return new WP_Error(
					'wp_mem_embed_mismatch',
					__( 'Embedded database at the requested index does not match databaseId.', 'wp-mem' ),
					array( 'status' => 422 )
				);
			}
			if ( null !== $filter_vid && (string) ( $attrs['viewId'] ?? '' ) !== $filter_vid ) {
				return new WP_Error(
					'wp_mem_embed_mismatch',
					__( 'Embedded database at the requested index does not match viewId.', 'wp-mem' ),
					array( 'status' => 422 )
				);
			}
			$target_idx = $req_idx;
		}
	} else {
		foreach ( $raw as $entry ) {
			$attrs = $entry['attrs'];
			if ( (int) ( $attrs['databaseId'] ?? 0 ) !== $filter_db ) {
				continue;
			}
			if ( null !== $filter_vid && (string) ( $attrs['viewId'] ?? '' ) !== $filter_vid ) {
				continue;
			}
			$target_idx = (int) $entry['embedIndex'];
			break;
		}
	}

	if ( $target_idx < 0 ) {
		return new WP_Error(
			'wp_mem_embed_not_found',
			__( 'No matching embedded database block found on this page.', 'wp-mem' ),
			array( 'status' => 404 )
		);
	}

	$removed_desc = wp_mem_mcp_views_describe_embed( $raw[ $target_idx ], false );
	$seen         = 0;
	$removed_raw  = null;
	$next_blocks  = wp_mem_mcp_views_remove_embed_at( $blocks, $target_idx, $seen, $removed_raw );
	$next_content = wp_mem_mcp_views_serialize_blocks( $next_blocks );

	$saved = wp_mem_mcp_request(
		'POST',
		'/document/' . $page_id,
		array( 'content' => $next_content )
	);
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}

	$after = array();
	wp_mem_mcp_views_collect_embeds( $next_blocks, $after );

	return array(
		'pageId'         => $page_id,
		'removed'        => true,
		'removedEmbed'   => $removed_desc,
		'remainingCount' => count( $after ),
	);
}

/**
 * Execute callback for query-view (#45–48, #50–53, #58).
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_views_exec_query_view( array $input ) {
	$db_id = (int) ( $input['databaseId'] ?? 0 );
	$db    = wp_mem_databases_load_db_or_error( $db_id, 'read' );
	if ( is_wp_error( $db ) ) {
		return $db;
	}

	$schema     = wp_mem_databases_get_schema( $db->ID );
	$schema_map = wp_mem_databases_schema_map( $schema );

	$view_id = trim( (string) ( $input['viewId'] ?? '' ) );
	if ( '' !== $view_id ) {
		$checked_view = wp_mem_mcp_views_check_view_read( $db, $view_id );
		if ( is_wp_error( $checked_view ) ) {
			return $checked_view;
		}
	}

	$preset_id = trim( (string) ( $input['presetId'] ?? '' ) );
	if ( '' !== $preset_id ) {
		$checked_preset = wp_mem_mcp_views_check_preset_read( $db, $preset_id );
		if ( is_wp_error( $checked_preset ) ) {
			return $checked_preset;
		}
	}

	$layout = strtolower( trim( (string) ( $input['layout'] ?? '' ) ) );
	if ( '' !== $layout && ! in_array( $layout, wp_mem_mcp_views_layouts(), true ) ) {
		return new WP_Error( 'invalid_layout', __( 'Unsupported database view layout.', 'wp-mem' ), array( 'status' => 422 ) );
	}

	$group_by_override = null;
	if ( array_key_exists( 'groupBy', $input ) ) {
		$gb = trim( (string) $input['groupBy'] );
		if ( '' !== $gb && ! isset( $schema_map[ $gb ] ) ) {
			return new WP_Error( 'unknown_field', sprintf( __( 'Unknown group field "%s".', 'wp-mem' ), sanitize_text_field( $gb ) ), array( 'status' => 422 ) );
		}
		$group_by_override = $gb;
	}

	$status_field = trim( (string) ( $input['statusField'] ?? '' ) );
	if ( '' !== $status_field && ( ! isset( $schema_map[ $status_field ] ) || 'status' !== (string) $schema_map[ $status_field ]['type'] ) ) {
		return new WP_Error( 'invalid_status_field', __( 'Board status field must be a status field.', 'wp-mem' ), array( 'status' => 422 ) );
	}

	$date_field = trim( (string) ( $input['dateField'] ?? '' ) );
	if ( '' !== $date_field && ( ! isset( $schema_map[ $date_field ] ) || 'date' !== (string) $schema_map[ $date_field ]['type'] ) ) {
		return new WP_Error( 'invalid_date_field', __( 'Calendar date field must be a date field.', 'wp-mem' ), array( 'status' => 422 ) );
	}

	$month = trim( (string) ( $input['month'] ?? '' ) );
	if ( '' !== $month && ! wp_mem_databases_is_valid_date( $month . '-01' ) ) {
		return new WP_Error( 'invalid_month', __( 'Use a calendar month in YYYY-MM format.', 'wp-mem' ), array( 'status' => 422 ) );
	}

	$search = trim( (string) ( $input['search'] ?? '' ) );
	if ( mb_strlen( $search ) > 200 ) {
		return new WP_Error( 'invalid_search', __( 'Search term must be at most 200 characters.', 'wp-mem' ), array( 'status' => 422 ) );
	}

	$page = 1;
	if ( array_key_exists( 'page', $input ) ) {
		$page = (int) $input['page'];
		if ( $page < 1 || $page > 10000 ) {
			return new WP_Error( 'invalid_page', __( 'Page number must be between 1 and 10000.', 'wp-mem' ), array( 'status' => 422 ) );
		}
	}

	$per_page = 0;
	if ( array_key_exists( 'perPage', $input ) ) {
		$per_page = (int) $input['perPage'];
		if ( $per_page < 1 || $per_page > 100 ) {
			return new WP_Error( 'invalid_per_page', __( 'Page size must be between 1 and 100.', 'wp-mem' ), array( 'status' => 422 ) );
		}
	}

	$lane_pages = array();
	if ( array_key_exists( 'lanePages', $input ) && is_array( $input['lanePages'] ) ) {
		$validated_lanes = wp_mem_mcp_views_validate_lane_pages( $input['lanePages'] );
		if ( is_wp_error( $validated_lanes ) ) {
			return $validated_lanes;
		}
		$lane_pages = $validated_lanes;
	}
	if ( array_key_exists( 'unassignedPage', $input ) ) {
		$unassigned_page = (int) $input['unassignedPage'];
		if ( $unassigned_page < 1 || $unassigned_page > 10000 ) {
			return new WP_Error( 'invalid_lane_pages', __( 'Unassigned lane page must be between 1 and 10000.', 'wp-mem' ), array( 'status' => 422 ) );
		}
		$lane_pages[''] = $unassigned_page;
	}

	$replace_filters = ! empty( $input['replaceFilters'] );
	$filters         = null;
	if ( array_key_exists( 'filters', $input ) && is_array( $input['filters'] ) ) {
		$validated_filters = wp_mem_mcp_views_validate_filters( $input['filters'], $schema );
		if ( is_wp_error( $validated_filters ) ) {
			return $validated_filters;
		}
		$filters = $validated_filters;
	} elseif ( $replace_filters ) {
		$filters = array();
	}

	$sort = null;
	if ( array_key_exists( 'sort', $input ) && is_array( $input['sort'] ) ) {
		$validated_sort = wp_mem_mcp_views_validate_sort( $input['sort'], $schema );
		if ( is_wp_error( $validated_sort ) ) {
			return $validated_sort;
		}
		$sort = $validated_sort;
	}

	if ( '' !== $status_field ) {
		// Direct query helper when statusField override is supplied (REST route omits statusField).
		$query_args = array(
			'lanePages'      => $lane_pages,
			'month'          => $month,
			'dateField'      => $date_field,
			'statusField'    => $status_field,
			'layout'         => $layout,
			'viewId'         => $view_id,
			'search'         => $search,
			'presetId'       => $preset_id,
			'page'           => $page,
			'perPage'        => $per_page,
			'replaceFilters' => $replace_filters,
		);
		if ( null !== $filters ) {
			$query_args['filters'] = $filters;
		}
		if ( null !== $sort ) {
			$query_args['sort'] = $sort;
		}
		$queried = wp_mem_databases_execute_view_query( $db, $query_args );
		if ( is_wp_error( $queried ) ) {
			return $queried;
		}
		$response = array(
			'database'   => wp_mem_databases_format_database( $db, false ),
			'activeView' => $queried['activeView'],
			'records'    => $queried['records'],
			'pagination' => $queried['pagination'],
			'people'     => wp_mem_databases_list_people(),
		);
	} else {
		$rest_params = array( 'page' => $page );
		if ( '' !== $view_id ) {
			$rest_params['viewId'] = $view_id;
		}
		if ( '' !== $layout ) {
			$rest_params['layout'] = $layout;
		}
		if ( '' !== $preset_id ) {
			$rest_params['presetId'] = $preset_id;
		}
		if ( '' !== $date_field ) {
			$rest_params['dateField'] = $date_field;
		}
		if ( '' !== $month ) {
			$rest_params['month'] = $month;
		}
		if ( '' !== $search ) {
			$rest_params['search'] = $search;
		}
		if ( $per_page > 0 ) {
			$rest_params['perPage'] = $per_page;
		}
		if ( $replace_filters ) {
			$rest_params['replaceFilters'] = 1;
		}
		if ( null !== $filters ) {
			$rest_params['filters'] = wp_json_encode( $filters );
		}
		if ( null !== $sort ) {
			$rest_params['sort'] = wp_json_encode( $sort );
		}
		if ( ! empty( $lane_pages ) ) {
			$rest_params['lanePages'] = wp_json_encode( $lane_pages );
		}

		$response = wp_mem_mcp_request( 'GET', '/databases/' . $db_id, $rest_params );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
	}

	$db_data          = is_array( $response['database'] ?? null ) ? $response['database'] : wp_mem_databases_format_database( $db, false );
	$active_view      = wp_mem_mcp_views_normalize_view( is_array( $response['activeView'] ?? null ) ? $response['activeView'] : array(), $schema, (int) $db->ID );
	$effective_layout = wp_mem_databases_resolve_layout( '' !== $layout ? $layout : $active_view['layout'], $schema );
	$active_view['effectiveLayout'] = $effective_layout;
	if ( null !== $group_by_override ) {
		$active_view['groupBy'] = $group_by_override;
	}

	$visible_fields  = $active_view['visibleFields'];
	$visible_columns = array();
	foreach ( $visible_fields as $fid ) {
		if ( isset( $schema_map[ $fid ] ) ) {
			$visible_columns[] = $schema_map[ $fid ];
		}
	}

	$records    = wp_mem_mcp_views_format_records( is_array( $response['records'] ?? null ) ? $response['records'] : array() );
	$pagination = is_array( $response['pagination'] ?? null ) ? $response['pagination'] : array(
		'page'       => 1,
		'perPage'    => $per_page ?: $active_view['pageSize'],
		'total'      => count( $records ),
		'totalPages' => 1,
		'hasMore'    => false,
		'lanes'      => array(),
	);
	$people     = is_array( $response['people'] ?? null ) ? $response['people'] : array();
	$projection = wp_mem_mcp_views_build_projection( $effective_layout, $active_view, $schema_map, $records, $pagination, $people, $month );

	return array(
		'databaseId'      => (int) ( $db_data['id'] ?? $db->ID ),
		'databaseTitle'   => (string) ( $db_data['title'] ?? $db->post_title ),
		'canEdit'         => (bool) ( $db_data['canEdit'] ?? false ),
		'canCreateRecord' => (bool) ( $db_data['canCreateRecord'] ?? false ),
		'schemaVersion'   => max( 1, (int) ( $db_data['schemaVersion'] ?? 1 ) ),
		'fields'          => $schema,
		'operatorsByType' => wp_mem_databases_operators_by_type(),
		'activeView'      => $active_view,
		'visibleFields'   => $visible_fields,
		'visibleColumns'  => $visible_columns,
		'records'         => $records,
		'pagination'      => $pagination,
		'projection'      => $projection,
	);
}

/**
 * Execute callback for list-views (#49, #50, #52).
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_views_exec_list_views( array $input ) {
	$db_id = (int) ( $input['databaseId'] ?? 0 );
	$db    = wp_mem_databases_load_db_or_error( $db_id, 'read' );
	if ( is_wp_error( $db ) ) {
		return $db;
	}

	$formatted = wp_mem_databases_format_database( $db, false );
	$schema    = $formatted['fields'];

	return array(
		'databaseId'      => (int) $db->ID,
		'defaultViewId'   => (string) $formatted['defaultViewId'],
		'canEdit'         => (bool) $formatted['canEdit'],
		'fields'          => $schema,
		'operatorsByType' => wp_mem_databases_operators_by_type(),
		'views'           => wp_mem_mcp_views_normalize_views( $formatted['views'], $schema, (int) $db->ID ),
	);
}

/**
 * Validate shared fields of create-view / update-view payloads (#49, #50, #52).
 *
 * @param array<string, mixed>             $input  Input params.
 * @param array<int, array<string, mixed>> $schema Database schema.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_views_prepare_view_body( array $input, array $schema ) {
	$body = array();

	if ( array_key_exists( 'name', $input ) ) {
		$name = sanitize_text_field( (string) $input['name'] );
		if ( '' === trim( $name ) ) {
			return new WP_Error( 'invalid_view_name', __( 'View name cannot be empty.', 'wp-mem' ), array( 'status' => 422 ) );
		}
		if ( mb_strlen( $name ) > 120 ) {
			return new WP_Error( 'invalid_view_name', __( 'View name must be at most 120 characters.', 'wp-mem' ), array( 'status' => 422 ) );
		}
		$body['name'] = $name;
	}

	if ( array_key_exists( 'layout', $input ) ) {
		$layout = strtolower( trim( (string) $input['layout'] ) );
		if ( ! in_array( $layout, wp_mem_mcp_views_layouts(), true ) ) {
			return new WP_Error( 'invalid_layout', __( 'Unsupported database view layout.', 'wp-mem' ), array( 'status' => 422 ) );
		}
		$body['layout'] = $layout;
	}

	if ( array_key_exists( 'visibility', $input ) ) {
		$vis = (string) $input['visibility'];
		if ( ! in_array( $vis, array( 'shared', 'private' ), true ) ) {
			return new WP_Error( 'invalid_visibility', __( 'Visibility must be shared or private.', 'wp-mem' ), array( 'status' => 422 ) );
		}
		$body['visibility'] = $vis;
	}

	foreach ( array( 'groupBy', 'statusField', 'dateField' ) as $key ) {
		if ( array_key_exists( $key, $input ) ) {
			$body[ $key ] = trim( (string) $input[ $key ] );
		}
	}

	if ( array_key_exists( 'visibleFields', $input ) ) {
		if ( ! is_array( $input['visibleFields'] ) ) {
			return new WP_Error( 'invalid_visible_fields', __( 'Visible fields must be a list.', 'wp-mem' ), array( 'status' => 422 ) );
		}
		$body['visibleFields'] = array_values( array_map( 'strval', $input['visibleFields'] ) );
	}

	if ( array_key_exists( 'filters', $input ) ) {
		$validated_filters = wp_mem_mcp_views_validate_filters( is_array( $input['filters'] ) ? $input['filters'] : array(), $schema );
		if ( is_wp_error( $validated_filters ) ) {
			return $validated_filters;
		}
		$body['filters'] = $validated_filters;
	}

	if ( array_key_exists( 'sort', $input ) ) {
		$validated_sort = wp_mem_mcp_views_validate_sort( is_array( $input['sort'] ) ? $input['sort'] : array(), $schema );
		if ( is_wp_error( $validated_sort ) ) {
			return $validated_sort;
		}
		$body['sort'] = $validated_sort;
	}

	if ( array_key_exists( 'pageSize', $input ) ) {
		$ps = (int) $input['pageSize'];
		if ( $ps < 1 || $ps > 100 ) {
			return new WP_Error( 'invalid_page_size', __( 'Page size must be between 1 and 100.', 'wp-mem' ), array( 'status' => 422 ) );
		}
		$body['pageSize'] = $ps;
	}

	return $body;
}

/**
 * Execute callback for create-view (#49, #50, #52).
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_views_exec_create_view( array $input ) {
	$db_id = (int) ( $input['databaseId'] ?? 0 );
	$db    = wp_mem_databases_load_db_or_error( $db_id, 'read' );
	if ( is_wp_error( $db ) ) {
		return $db;
	}

	$schema = wp_mem_databases_get_schema( $db->ID );
	$body   = wp_mem_mcp_views_prepare_view_body( $input, $schema );
	if ( is_wp_error( $body ) ) {
		return $body;
	}
	if ( ! empty( $input['setAsDefault'] ) && 'private' === ( $body['visibility'] ?? 'shared' ) ) {
		return new WP_Error( 'invalid_default_view', __( 'Choose a shared view as the database default.', 'wp-mem' ), array( 'status' => 422 ) );
	}

	$res = wp_mem_mcp_request( 'POST', '/databases/' . $db_id . '/views', $body );
	if ( is_wp_error( $res ) ) {
		return $res;
	}

	$created = wp_mem_mcp_views_normalize_view( is_array( $res['view'] ?? null ) ? $res['view'] : array(), $schema, $db_id );
	if ( ! empty( $input['setAsDefault'] ) && '' !== $created['id'] ) {
		$def_res = wp_mem_mcp_request( 'PATCH', '/databases/' . $db_id, array( 'defaultViewId' => $created['id'] ) );
		if ( is_wp_error( $def_res ) ) {
			return $def_res;
		}
	}

	$formatted = wp_mem_databases_format_database( get_post( $db_id ), false );
	return array(
		'databaseId'    => $db_id,
		'defaultViewId' => (string) $formatted['defaultViewId'],
		'view'          => $created,
		'views'         => wp_mem_mcp_views_normalize_views( $formatted['views'], $schema, $db_id ),
	);
}

/**
 * Execute callback for update-view (#49, #50, #52).
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_views_exec_update_view( array $input ) {
	$db_id   = (int) ( $input['databaseId'] ?? 0 );
	$view_id = trim( (string) ( $input['viewId'] ?? '' ) );
	if ( ! wp_mem_mcp_views_is_safe_id( $view_id ) ) {
		return new WP_Error( 'invalid_view_id', __( 'Invalid view identifier.', 'wp-mem' ), array( 'status' => 422 ) );
	}

	$db = wp_mem_databases_load_db_or_error( $db_id, 'read' );
	if ( is_wp_error( $db ) ) {
		return $db;
	}

	$schema = wp_mem_databases_get_schema( $db->ID );
	$body   = wp_mem_mcp_views_prepare_view_body( $input, $schema );
	if ( is_wp_error( $body ) ) {
		return $body;
	}

	$set_as_default = ! empty( $input['setAsDefault'] );
	if ( empty( $body ) && ! $set_as_default ) {
		return new WP_Error( 'empty_update', __( 'Provide at least one view property to update.', 'wp-mem' ), array( 'status' => 422 ) );
	}

	$updated_view = null;
	if ( ! empty( $body ) ) {
		$res = wp_mem_mcp_request( 'PATCH', '/databases/' . $db_id . '/views/' . $view_id, $body );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$updated_view = wp_mem_mcp_views_normalize_view( is_array( $res['view'] ?? null ) ? $res['view'] : array(), $schema, $db_id );
	} else {
		$checked = wp_mem_mcp_views_check_view_read( $db, $view_id );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}
		$updated_view = wp_mem_mcp_views_normalize_view( $checked, $schema, $db_id );
	}

	if ( $set_as_default ) {
		$def_res = wp_mem_mcp_request( 'PATCH', '/databases/' . $db_id, array( 'defaultViewId' => $view_id ) );
		if ( is_wp_error( $def_res ) ) {
			return $def_res;
		}
	}

	$formatted = wp_mem_databases_format_database( get_post( $db_id ), false );
	return array(
		'databaseId'    => $db_id,
		'defaultViewId' => (string) $formatted['defaultViewId'],
		'view'          => $updated_view,
		'views'         => wp_mem_mcp_views_normalize_views( $formatted['views'], $schema, $db_id ),
	);
}

/**
 * Execute callback for delete-view (#49).
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_views_exec_delete_view( array $input ) {
	$db_id   = (int) ( $input['databaseId'] ?? 0 );
	$view_id = trim( (string) ( $input['viewId'] ?? '' ) );
	if ( ! wp_mem_mcp_views_is_safe_id( $view_id ) ) {
		return new WP_Error( 'invalid_view_id', __( 'Invalid view identifier.', 'wp-mem' ), array( 'status' => 422 ) );
	}

	$res = wp_mem_mcp_request( 'DELETE', '/databases/' . $db_id . '/views/' . $view_id );
	if ( is_wp_error( $res ) ) {
		return $res;
	}

	$db        = get_post( $db_id );
	$formatted = $db instanceof WP_Post ? wp_mem_databases_format_database( $db, false ) : array(
		'defaultViewId' => '',
		'fields'        => array(),
		'views'         => array(),
	);

	return array(
		'databaseId'    => $db_id,
		'deleted'       => true,
		'deletedViewId' => $view_id,
		'defaultViewId' => (string) $formatted['defaultViewId'],
		'views'         => wp_mem_mcp_views_normalize_views( $formatted['views'], $formatted['fields'], $db_id ),
	);
}

/**
 * Execute callback for list-presets (#50, #51).
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_views_exec_list_presets( array $input ) {
	$db_id = (int) ( $input['databaseId'] ?? 0 );
	$db    = wp_mem_databases_load_db_or_error( $db_id, 'read' );
	if ( is_wp_error( $db ) ) {
		return $db;
	}

	return array(
		'databaseId'      => $db_id,
		'canManage'       => wp_mem_databases_can_edit_post( $db ),
		'operatorsByType' => wp_mem_databases_operators_by_type(),
		'presets'         => wp_mem_databases_get_presets( $db->ID ),
	);
}

/**
 * Execute callback for create-preset (#51).
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_views_exec_create_preset( array $input ) {
	$db_id = (int) ( $input['databaseId'] ?? 0 );
	$db    = wp_mem_databases_load_db_or_error( $db_id, 'read' );
	if ( is_wp_error( $db ) ) {
		return $db;
	}

	$visibility = (string) ( $input['visibility'] ?? 'shared' );
	if ( ! in_array( $visibility, array( 'shared', 'private' ), true ) ) {
		return new WP_Error( 'invalid_visibility', __( 'Visibility must be shared or private.', 'wp-mem' ), array( 'status' => 422 ) );
	}
	if ( 'shared' === $visibility && ! wp_mem_databases_can_edit_post( $db ) ) {
		return new WP_Error( 'wp_mem_preset_forbidden', __( 'Only editors may create shared quick filters.', 'wp-mem' ), array( 'status' => 403 ) );
	}

	$name = sanitize_text_field( (string) ( $input['name'] ?? '' ) );
	if ( '' === trim( $name ) ) {
		return new WP_Error( 'invalid_preset', __( 'Preset name is required.', 'wp-mem' ), array( 'status' => 422 ) );
	}
	if ( mb_strlen( $name ) > 120 ) {
		return new WP_Error( 'invalid_preset', __( 'Preset name must be at most 120 characters.', 'wp-mem' ), array( 'status' => 422 ) );
	}

	$schema  = wp_mem_databases_get_schema( $db->ID );
	$filters = wp_mem_mcp_views_validate_filters( is_array( $input['filters'] ?? null ) ? $input['filters'] : array(), $schema );
	if ( is_wp_error( $filters ) ) {
		return $filters;
	}
	if ( empty( $filters ) ) {
		return new WP_Error( 'invalid_preset', __( 'Add at least one filter rule before saving a preset.', 'wp-mem' ), array( 'status' => 422 ) );
	}

	$res = wp_mem_mcp_request(
		'POST',
		'/databases/' . $db_id . '/presets',
		array(
			'name'       => $name,
			'visibility' => $visibility,
			'filters'    => $filters,
		)
	);
	if ( is_wp_error( $res ) ) {
		return $res;
	}

	return array(
		'databaseId' => $db_id,
		'preset'     => $res['preset'],
		'presets'    => is_array( $res['presets'] ?? null ) ? array_values( $res['presets'] ) : array(),
	);
}

/**
 * Execute callback for update-preset (#51).
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_views_exec_update_preset( array $input ) {
	$db_id     = (int) ( $input['databaseId'] ?? 0 );
	$preset_id = trim( (string) ( $input['presetId'] ?? '' ) );
	if ( ! wp_mem_mcp_views_is_safe_id( $preset_id ) ) {
		return new WP_Error( 'invalid_preset_id', __( 'Invalid preset identifier.', 'wp-mem' ), array( 'status' => 422 ) );
	}

	$db = wp_mem_databases_load_db_or_error( $db_id, 'read' );
	if ( is_wp_error( $db ) ) {
		return $db;
	}

	$schema = wp_mem_databases_get_schema( $db->ID );
	$body   = array();

	if ( array_key_exists( 'name', $input ) ) {
		$name = sanitize_text_field( (string) $input['name'] );
		if ( '' === trim( $name ) ) {
			return new WP_Error( 'invalid_preset', __( 'Preset name is required.', 'wp-mem' ), array( 'status' => 422 ) );
		}
		if ( mb_strlen( $name ) > 120 ) {
			return new WP_Error( 'invalid_preset', __( 'Preset name must be at most 120 characters.', 'wp-mem' ), array( 'status' => 422 ) );
		}
		$body['name'] = $name;
	}

	if ( array_key_exists( 'visibility', $input ) ) {
		$vis = (string) $input['visibility'];
		if ( ! in_array( $vis, array( 'shared', 'private' ), true ) ) {
			return new WP_Error( 'invalid_visibility', __( 'Visibility must be shared or private.', 'wp-mem' ), array( 'status' => 422 ) );
		}
		$body['visibility'] = $vis;
	}

	if ( array_key_exists( 'filters', $input ) ) {
		$filters = wp_mem_mcp_views_validate_filters( is_array( $input['filters'] ) ? $input['filters'] : array(), $schema );
		if ( is_wp_error( $filters ) ) {
			return $filters;
		}
		if ( empty( $filters ) ) {
			return new WP_Error( 'invalid_preset', __( 'Add at least one filter rule before saving a preset.', 'wp-mem' ), array( 'status' => 422 ) );
		}
		$body['filters'] = $filters;
	}

	if ( empty( $body ) ) {
		return new WP_Error( 'empty_update', __( 'Provide a preset name, visibility or filter rules to update.', 'wp-mem' ), array( 'status' => 422 ) );
	}

	$res = wp_mem_mcp_request( 'PATCH', '/databases/' . $db_id . '/presets/' . $preset_id, $body );
	if ( is_wp_error( $res ) ) {
		return $res;
	}

	return array(
		'databaseId' => $db_id,
		'preset'     => $res['preset'],
		'presets'    => is_array( $res['presets'] ?? null ) ? array_values( $res['presets'] ) : array(),
	);
}

/**
 * Execute callback for delete-preset (#51).
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_views_exec_delete_preset( array $input ) {
	$db_id     = (int) ( $input['databaseId'] ?? 0 );
	$preset_id = trim( (string) ( $input['presetId'] ?? '' ) );
	if ( ! wp_mem_mcp_views_is_safe_id( $preset_id ) ) {
		return new WP_Error( 'invalid_preset_id', __( 'Invalid preset identifier.', 'wp-mem' ), array( 'status' => 422 ) );
	}

	$db = wp_mem_databases_load_db_or_error( $db_id, 'read' );
	if ( is_wp_error( $db ) ) {
		return $db;
	}

	$res = wp_mem_mcp_request( 'DELETE', '/databases/' . $db_id . '/presets/' . $preset_id );
	if ( is_wp_error( $res ) ) {
		return $res;
	}

	return array(
		'databaseId'      => $db_id,
		'deleted'         => true,
		'deletedPresetId' => $preset_id,
		'presets'         => is_array( $res['presets'] ?? null ) ? array_values( $res['presets'] ) : array(),
	);
}

// -----------------------------------------------------------------------------
// Ability registrations
// -----------------------------------------------------------------------------

wp_mem_mcp_register(
	'embed-database',
	array( 43, 44 ),
	'Embed a database view or repair an unavailable view',
	'Insert a linked database block in an editable document. To repair an unavailable view in place, pass replaceEmbedIndex from list-embedded-databases and a readable viewId. This preserves the layout, page size and surrounding blocks.',
	'write',
	array(
		'pageId'            => wp_mem_mcp_id( 'Editable workspace document ID to insert the database block into.' ),
		'databaseId'        => wp_mem_mcp_id( 'Readable source database ID to link.' ),
		'viewId'            => array( 'type' => 'string', 'maxLength' => 64, 'description' => 'Optional accessible saved view ID belonging to databaseId. Omit to use the database default view.' ),
		'layout'            => wp_mem_mcp_string( 'Optional layout override for the embedded view.', wp_mem_mcp_views_layouts() ),
		'perPage'           => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Optional rows per page (1-100, default 25).' ),
		'position'          => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Optional 0-based top-level block insertion index; defaults to appending at the end.' ),
		'replaceEmbedIndex' => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Repair only this zero-based embedIndex with reason view_unavailable. Provide viewId and omit position, layout and perPage.' ),
	),
	array( 'pageId', 'databaseId' ),
	'wp_mem_mcp_views_exec_embed_database',
	'wp_mem_mcp_views_can_embed_database',
	array(
		'pageId'     => wp_mem_mcp_id(),
		'blockIndex' => array( 'type' => 'integer', 'minimum' => 0 ),
		'embedIndex' => array( 'type' => 'integer', 'minimum' => 0 ),
		'embed'      => wp_mem_mcp_views_embed_schema(),
		'embeds'     => wp_mem_mcp_list( wp_mem_mcp_views_embed_schema() ),
	)
);

wp_mem_mcp_register(
	'list-embedded-databases',
	array( 43, 44 ),
	'List embedded databases in a document',
	'Inspect all wp-mem/database blocks embedded in a readable document, returning each embed configuration and (when includeRecords is true) live permission-filtered records for accessible databases and views without disclosing restricted targets.',
	'read',
	array(
		'pageId'         => wp_mem_mcp_id( 'Readable workspace document ID.' ),
		'includeRecords' => array( 'type' => 'boolean', 'description' => 'Whether to query live records for each accessible embedded view (default true).' ),
	),
	array( 'pageId' ),
	'wp_mem_mcp_views_exec_list_embedded_databases',
	'wp_mem_mcp_views_can_read_page',
	array(
		'pageId' => wp_mem_mcp_id(),
		'embeds' => wp_mem_mcp_list( wp_mem_mcp_views_embed_schema() ),
	)
);

wp_mem_mcp_register(
	'remove-embedded-database',
	array( 43, 44 ),
	'Remove an embedded database block from a document',
	'Remove a wp-mem/database block from an editable document by embedIndex or databaseId/viewId while leaving the source database and all of its records untouched.',
	'destructive',
	array(
		'pageId'     => wp_mem_mcp_id( 'Editable workspace document ID.' ),
		'embedIndex' => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Zero-based index among wp-mem/database blocks on the page.' ),
		'databaseId' => wp_mem_mcp_id( 'Match an embed referencing this source database ID.' ),
		'viewId'     => array( 'type' => 'string', 'maxLength' => 64, 'description' => 'Optional saved view ID to narrow matching when removing an embed.' ),
	),
	array( 'pageId' ),
	'wp_mem_mcp_views_exec_remove_embedded_database',
	'wp_mem_mcp_views_can_edit_page',
	array(
		'pageId'         => wp_mem_mcp_id(),
		'removed'        => array( 'type' => 'boolean' ),
		'removedEmbed'   => wp_mem_mcp_views_embed_schema(),
		'remainingCount' => array( 'type' => 'integer', 'minimum' => 0 ),
	)
);

wp_mem_mcp_register(
	'query-view',
	array( 45, 46, 47, 48, 50, 51, 52, 53, 58 ),
	'Query a database view and layout projection',
	'Query a readable database using an accessible saved view or layout (table, list, grid, board, calendar) with typed filters, viewer-relative quick presets, database-scoped search across titles/properties/visible relation and person labels/bodies, multi-field sorting, grouping, bounded pagination (1-100 per page), and independent board lane cursors.',
	'read',
	array(
		'databaseId'     => wp_mem_mcp_id( 'Readable source database ID.' ),
		'viewId'         => array( 'type' => 'string', 'maxLength' => 64, 'description' => 'Optional accessible saved view ID. Private views of other users and unknown IDs are rejected.' ),
		'layout'         => wp_mem_mcp_string( 'Optional layout override (table, list, grid, gallery, board, calendar).', wp_mem_mcp_views_layouts() ),
		'presetId'       => array( 'type' => 'string', 'maxLength' => 64, 'description' => 'Optional saved quick filter preset ID (e.g. preset_my_open).' ),
		'filters'        => array(
			'type'        => 'array',
			'maxItems'    => 25,
			'items'       => wp_mem_mcp_views_filter_rule_schema(),
			'description' => 'Optional typed filter rules (at most 25), combined with saved view filters unless replaceFilters is true.',
		),
		'replaceFilters' => array( 'type' => 'boolean', 'description' => 'When true, replaces the saved view filters with the supplied filters instead of appending.' ),
		'sort'           => array(
			'type'        => 'array',
			'maxItems'    => 12,
			'items'       => wp_mem_mcp_views_sort_rule_schema(),
			'description' => 'Optional ordered sort rules (at most 12). Ties break deterministically by record ID ascending.',
		),
		'groupBy'        => wp_mem_mcp_string( 'Optional schema field ID to group table/list/grid records by, or empty string to ungroup. Board lanes group by a status field via statusField.' ),
		'statusField'    => wp_mem_mcp_string( 'Optional status field ID for board layout lanes (must be a status field; optional status fields can be cleared to "" for Unassigned).' ),
		'dateField'      => wp_mem_mcp_string( 'Optional date field ID for calendar layout plotting.' ),
		'month'          => array( 'type' => 'string', 'pattern' => '^\d{4}-\d{2}$', 'description' => 'Optional calendar month in YYYY-MM format (defaults to current UTC month).' ),
		'search'         => array( 'type' => 'string', 'maxLength' => 200, 'description' => 'Optional bounded search query matched across record titles, properties and page bodies within this database only.' ),
		'page'           => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 10000, 'description' => '1-based page number (or undated records page in calendar layout).' ),
		'perPage'        => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Bounded page size (1-100; defaults to saved view pageSize).' ),
		'lanePages'      => array(
			'type'                 => 'object',
			'description'          => 'Optional board lane cursors mapping status label to 1-based page number (max 50 lanes).',
			'additionalProperties' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 10000 ),
		),
		'unassignedPage' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 10000, 'description' => 'Optional 1-based page number for the board Unassigned lane.' ),
	),
	array( 'databaseId' ),
	'wp_mem_mcp_views_exec_query_view',
	'wp_mem_mcp_views_can_read_db',
	array(
		'databaseId'      => wp_mem_mcp_id(),
		'databaseTitle'   => wp_mem_mcp_string(),
		'canEdit'         => array( 'type' => 'boolean' ),
		'canCreateRecord' => array( 'type' => 'boolean' ),
		'schemaVersion'   => array( 'type' => 'integer', 'minimum' => 1 ),
		'fields'          => wp_mem_mcp_list( wp_mem_mcp_views_field_schema() ),
		'operatorsByType' => wp_mem_mcp_views_operators_schema(),
		'activeView'      => wp_mem_mcp_views_view_schema(),
		'visibleFields'   => wp_mem_mcp_list( wp_mem_mcp_string() ),
		'visibleColumns'  => wp_mem_mcp_list( wp_mem_mcp_views_field_schema() ),
		'records'         => wp_mem_mcp_list( wp_mem_mcp_views_record_schema() ),
		'pagination'      => wp_mem_mcp_views_pagination_schema(),
		'projection'      => wp_mem_mcp_object(
			array(
				'layout'      => wp_mem_mcp_string(),
				'groupBy'     => wp_mem_mcp_string(),
				'groups'      => wp_mem_mcp_list(
					wp_mem_mcp_object(
						array(
							'key'       => wp_mem_mcp_string(),
							'label'     => wp_mem_mcp_string(),
							'count'     => array( 'type' => 'integer', 'minimum' => 0 ),
							'recordIds' => wp_mem_mcp_list( wp_mem_mcp_id() ),
						),
						array( 'key', 'label', 'count', 'recordIds' )
					)
				),
				'statusField' => wp_mem_mcp_string(),
				'lanes'       => wp_mem_mcp_list(
					wp_mem_mcp_object(
						array(
							'key'          => wp_mem_mcp_string(),
							'label'        => wp_mem_mcp_string(),
							'isUnassigned' => array( 'type' => 'boolean' ),
							'page'         => array( 'type' => 'integer', 'minimum' => 1 ),
							'total'        => array( 'type' => 'integer', 'minimum' => 0 ),
							'totalPages'   => array( 'type' => 'integer', 'minimum' => 1 ),
							'hasMore'      => array( 'type' => 'boolean' ),
							'recordIds'    => wp_mem_mcp_list( wp_mem_mcp_id() ),
						),
						array( 'key', 'label', 'isUnassigned', 'page', 'total', 'totalPages', 'hasMore', 'recordIds' )
					)
				),
				'dateField'   => wp_mem_mcp_string(),
				'month'       => wp_mem_mcp_string(),
				'windowStart' => wp_mem_mcp_string(),
				'windowEnd'   => wp_mem_mcp_string(),
				'days'        => wp_mem_mcp_list(
					wp_mem_mcp_object(
						array(
							'date'      => wp_mem_mcp_string(),
							'inMonth'   => array( 'type' => 'boolean' ),
							'recordIds' => wp_mem_mcp_list( wp_mem_mcp_id() ),
						),
						array( 'date', 'inMonth', 'recordIds' )
					)
				),
				'undated'     => array(
					'type'                 => array( 'object', 'null' ),
					'additionalProperties' => false,
					'properties'           => array(
						'recordIds'  => wp_mem_mcp_list( wp_mem_mcp_id() ),
						'page'       => array( 'type' => 'integer', 'minimum' => 1 ),
						'total'      => array( 'type' => 'integer', 'minimum' => 0 ),
						'totalPages' => array( 'type' => 'integer', 'minimum' => 1 ),
						'hasMore'    => array( 'type' => 'boolean' ),
					),
				),
			),
			array( 'layout', 'groupBy', 'groups', 'statusField', 'lanes', 'dateField', 'month', 'windowStart', 'windowEnd', 'days' )
		),
	)
);

wp_mem_mcp_register(
	'list-views',
	array( 49, 50, 52 ),
	'List saved views for a database',
	'Return all saved views visible to the current user (shared views and the caller’s own private views), the default view ID, schema fields, and supported filter operators by field type.',
	'read',
	array(
		'databaseId' => wp_mem_mcp_id( 'Readable source database ID.' ),
	),
	array( 'databaseId' ),
	'wp_mem_mcp_views_exec_list_views',
	'wp_mem_mcp_views_can_read_db',
	array(
		'databaseId'      => wp_mem_mcp_id(),
		'defaultViewId'   => wp_mem_mcp_string(),
		'canEdit'         => array( 'type' => 'boolean' ),
		'fields'          => wp_mem_mcp_list( wp_mem_mcp_views_field_schema() ),
		'operatorsByType' => wp_mem_mcp_views_operators_schema(),
		'views'           => wp_mem_mcp_list( wp_mem_mcp_views_view_schema() ),
	)
);

wp_mem_mcp_register(
	'create-view',
	array( 49, 50, 52 ),
	'Create a named saved view',
	'Create a named shared or private saved view on a readable database with validated layout, sorting, grouping, typed filters, ordered visible fields, and page size. Readers may create private views; editors may create shared views.',
	'write',
	array(
		'databaseId'    => wp_mem_mcp_id( 'Target database ID.' ),
		'name'          => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 120, 'description' => 'Display name for the saved view.' ),
		'layout'        => wp_mem_mcp_string( 'View layout.', wp_mem_mcp_views_layouts() ),
		'visibility'    => wp_mem_mcp_string( 'shared (editors only) or private (visible only to creator).', array( 'shared', 'private' ) ),
		'groupBy'       => wp_mem_mcp_string( 'Optional schema field ID to group rows by.' ),
		'statusField'   => wp_mem_mcp_string( 'Optional status field ID for board lanes.' ),
		'dateField'     => wp_mem_mcp_string( 'Optional date field ID for calendar plotting.' ),
		'sort'          => array( 'type' => 'array', 'maxItems' => 12, 'items' => wp_mem_mcp_views_sort_rule_schema() ),
		'filters'       => array( 'type' => 'array', 'maxItems' => 25, 'items' => wp_mem_mcp_views_filter_rule_schema() ),
		'visibleFields' => array( 'type' => 'array', 'items' => wp_mem_mcp_string(), 'description' => 'Ordered list of schema field IDs shown in this view.' ),
		'pageSize'      => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Default records per page (1-100).' ),
		'setAsDefault'  => array( 'type' => 'boolean', 'description' => 'When true on a shared view by a database editor, sets this view as the database default.' ),
	),
	array( 'databaseId', 'name' ),
	'wp_mem_mcp_views_exec_create_view',
	'wp_mem_mcp_views_can_create_view',
	array(
		'databaseId'    => wp_mem_mcp_id(),
		'defaultViewId' => wp_mem_mcp_string(),
		'view'          => wp_mem_mcp_views_view_schema(),
		'views'         => wp_mem_mcp_list( wp_mem_mcp_views_view_schema() ),
	)
);

wp_mem_mcp_register(
	'update-view',
	array( 49, 50, 52 ),
	'Update a saved view',
	'Update a single named saved view’s layout, name, visibility, grouping, sorting, typed filters, ordered visibleFields, page size or default state without modifying other views or records.',
	'set',
	array(
		'databaseId'    => wp_mem_mcp_id( 'Source database ID.' ),
		'viewId'        => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'description' => 'Saved view ID to update.' ),
		'name'          => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 120 ),
		'layout'        => wp_mem_mcp_string( 'View layout.', wp_mem_mcp_views_layouts() ),
		'visibility'    => wp_mem_mcp_string( 'Visibility scope.', array( 'shared', 'private' ) ),
		'groupBy'       => wp_mem_mcp_string( 'Schema field ID to group by, or empty string to clear.' ),
		'statusField'   => wp_mem_mcp_string( 'Status field ID for board layout, or empty string to reset.' ),
		'dateField'     => wp_mem_mcp_string( 'Date field ID for calendar layout, or empty string to reset.' ),
		'sort'          => array( 'type' => 'array', 'maxItems' => 12, 'items' => wp_mem_mcp_views_sort_rule_schema() ),
		'filters'       => array( 'type' => 'array', 'maxItems' => 25, 'items' => wp_mem_mcp_views_filter_rule_schema() ),
		'visibleFields' => array( 'type' => 'array', 'items' => wp_mem_mcp_string(), 'description' => 'Ordered list of schema field IDs shown in this view.' ),
		'pageSize'      => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100 ),
		'setAsDefault'  => array( 'type' => 'boolean', 'description' => 'When true on a shared view by a database editor, makes this view the database default.' ),
	),
	array( 'databaseId', 'viewId' ),
	'wp_mem_mcp_views_exec_update_view',
	'wp_mem_mcp_views_can_mutate_view',
	array(
		'databaseId'    => wp_mem_mcp_id(),
		'defaultViewId' => wp_mem_mcp_string(),
		'view'          => wp_mem_mcp_views_view_schema(),
		'views'         => wp_mem_mcp_list( wp_mem_mcp_views_view_schema() ),
	)
);

wp_mem_mcp_register(
	'delete-view',
	array( 49 ),
	'Delete a saved view',
	'Delete a named saved view (keeping at least one shared view on the database) without deleting any database records. Private views may only be deleted by their owner; shared views require edit access.',
	'delete',
	array(
		'databaseId' => wp_mem_mcp_id( 'Source database ID.' ),
		'viewId'     => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'description' => 'Saved view ID to delete.' ),
	),
	array( 'databaseId', 'viewId' ),
	'wp_mem_mcp_views_exec_delete_view',
	'wp_mem_mcp_views_can_mutate_view',
	array(
		'databaseId'    => wp_mem_mcp_id(),
		'deleted'       => array( 'type' => 'boolean' ),
		'deletedViewId' => wp_mem_mcp_string(),
		'defaultViewId' => wp_mem_mcp_string(),
		'views'         => wp_mem_mcp_list( wp_mem_mcp_views_view_schema() ),
	)
);

wp_mem_mcp_register(
	'list-presets',
	array( 50, 51 ),
	'List quick filter presets for a database',
	'List saved quick filter presets (including viewer-relative presets like My open items) and supported filter operators for a readable database.',
	'read',
	array(
		'databaseId' => wp_mem_mcp_id( 'Readable source database ID.' ),
	),
	array( 'databaseId' ),
	'wp_mem_mcp_views_exec_list_presets',
	'wp_mem_mcp_views_can_read_db',
	array(
		'databaseId'      => wp_mem_mcp_id(),
		'canManage'       => array( 'type' => 'boolean' ),
		'operatorsByType' => wp_mem_mcp_views_operators_schema(),
		'presets'         => wp_mem_mcp_list( wp_mem_mcp_views_preset_schema() ),
	)
);

wp_mem_mcp_register(
	'create-preset',
	array( 51 ),
	'Create a quick filter preset',
	'Save a reusable named quick filter preset with validated typed filter rules on a readable database. Readers may create private presets; database editors may create shared presets.',
	'write',
	array(
		'databaseId' => wp_mem_mcp_id( 'Readable source database ID.' ),
		'name'       => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 120, 'description' => 'Display name for the quick filter preset.' ),
		'visibility' => wp_mem_mcp_string( 'shared (editors only, default) or private (visible only to creator).', array( 'shared', 'private' ) ),
		'filters'    => array(
			'type'     => 'array',
			'minItems' => 1,
			'maxItems' => 25,
			'items'    => wp_mem_mcp_views_filter_rule_schema(),
		),
	),
	array( 'databaseId', 'name', 'filters' ),
	'wp_mem_mcp_views_exec_create_preset',
	'wp_mem_mcp_views_can_create_preset',
	array(
		'databaseId' => wp_mem_mcp_id(),
		'preset'     => wp_mem_mcp_views_preset_schema(),
		'presets'    => wp_mem_mcp_list( wp_mem_mcp_views_preset_schema() ),
	)
);

wp_mem_mcp_register(
	'update-preset',
	array( 51 ),
	'Update a quick filter preset',
	'Rename or modify filter rules and visibility of a saved quick filter preset without altering views, other presets or records. Private presets may only be changed by their owner; shared presets require database edit access.',
	'set',
	array(
		'databaseId' => wp_mem_mcp_id( 'Source database ID.' ),
		'presetId'   => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'description' => 'Saved preset ID to update.' ),
		'name'       => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 120, 'description' => 'Updated display name for the quick filter preset.' ),
		'visibility' => wp_mem_mcp_string( 'Visibility scope.', array( 'shared', 'private' ) ),
		'filters'    => array(
			'type'     => 'array',
			'minItems' => 1,
			'maxItems' => 25,
			'items'    => wp_mem_mcp_views_filter_rule_schema(),
		),
	),
	array( 'databaseId', 'presetId' ),
	'wp_mem_mcp_views_exec_update_preset',
	'wp_mem_mcp_views_can_mutate_preset',
	array(
		'databaseId' => wp_mem_mcp_id(),
		'preset'     => wp_mem_mcp_views_preset_schema(),
		'presets'    => wp_mem_mcp_list( wp_mem_mcp_views_preset_schema() ),
	)
);

wp_mem_mcp_register(
	'delete-preset',
	array( 51 ),
	'Delete a quick filter preset',
	'Delete a saved quick filter preset without altering views, other presets or records. Private presets may only be deleted by their owner; shared presets require database edit access.',
	'delete',
	array(
		'databaseId' => wp_mem_mcp_id( 'Source database ID.' ),
		'presetId'   => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'description' => 'Saved preset ID to delete.' ),
	),
	array( 'databaseId', 'presetId' ),
	'wp_mem_mcp_views_exec_delete_preset',
	'wp_mem_mcp_views_can_mutate_preset',
	array(
		'databaseId'      => wp_mem_mcp_id(),
		'deleted'         => array( 'type' => 'boolean' ),
		'deletedPresetId' => wp_mem_mcp_string(),
		'presets'         => wp_mem_mcp_list( wp_mem_mcp_views_preset_schema() ),
	)
);
