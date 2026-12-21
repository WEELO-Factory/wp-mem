<?php
/**
 * WordPress Abilities API operations for workspace databases, typed schemas,
 * database records, relations, reciprocal links and entry templates
 * (roadmap #4, #40–42, #54–57).
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

/**
 * Schema for a single typed database field value or default.
 *
 * @param string $description Human-readable description.
 * @return array<string, mixed>
 */
function wp_mem_mcp_databases_field_value_schema( string $description = '' ): array {
	$schema = array(
		'type'  => array( 'string', 'number', 'boolean', 'array', 'null' ),
		'items' => array(
			'type' => array( 'string', 'integer' ),
		),
	);
	if ( '' !== $description ) {
		$schema['description'] = $description;
	}
	return $schema;
}

/**
 * Schema for an associative map of database field IDs to typed values.
 *
 * @param string $description Human-readable description.
 * @return array<string, mixed>
 */
function wp_mem_mcp_databases_fields_map_schema( string $description = '' ): array {
	$schema = array(
		'type'                 => 'object',
		'additionalProperties' => wp_mem_mcp_databases_field_value_schema(),
	);
	if ( '' !== $description ) {
		$schema['description'] = $description;
	}
	return $schema;
}

/**
 * Schema for a database field definition (input or output).
 *
 * @param bool $for_input Whether building an input schema.
 * @return array<string, mixed>
 */
function wp_mem_mcp_databases_field_def_schema( bool $for_input = false ): array {
	$properties = array(
		'id'                => wp_mem_mcp_string( 'Field identifier (lowercase letters, digits, hyphens or underscores). Generated from name if omitted on input.' ),
		'name'              => wp_mem_mcp_string( 'Display label for the field.' ),
		'type'              => wp_mem_mcp_string(
			'Typed field kind.',
			array( 'text', 'number', 'date', 'boolean', 'person', 'status', 'tags', 'relation' )
		),
		'options'           => wp_mem_mcp_list( wp_mem_mcp_string( 'Allowed option label.' ) ) + array(
			'description' => 'Allowed option labels for status or tags fields.',
		),
		'default'           => wp_mem_mcp_databases_field_value_schema( 'Default value applied to new records when omitted.' ),
		'targetDb'          => wp_mem_mcp_id( 'Target workspace database ID for relation fields.' ),
		'reciprocalFieldId' => wp_mem_mcp_string( 'Paired relation field ID on the target database for bidirectional sync.' ),
		'reciprocalName'    => wp_mem_mcp_string( 'Optional label used when creating a paired reciprocal relation field on the target database.' ),
	);

	return wp_mem_mcp_object(
		$properties,
		$for_input ? array( 'name', 'type' ) : array( 'id', 'name', 'type', 'options' )
	);
}

/**
 * Schema for a minimal WordPress user reference (ID and display name only).
 *
 * @param string $description Human-readable description.
 * @return array<string, mixed>
 */
function wp_mem_mcp_databases_user_ref_schema( string $description = '' ): array {
	$schema = wp_mem_mcp_object(
		array(
			'id'   => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => 'WordPress user ID.',
			),
			'name' => wp_mem_mcp_string( 'User display name.' ),
		),
		array( 'id', 'name' )
	);
	if ( '' !== $description ) {
		$schema['description'] = $description;
	}
	return $schema;
}

/**
 * Schema for a database view filter rule.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_databases_filter_rule_schema(): array {
	return wp_mem_mcp_object(
		array(
			'field' => wp_mem_mcp_string( 'Field ID being filtered.' ),
			'op'    => wp_mem_mcp_string( 'Filter operator valid for the field type.' ),
			'value' => array(
				'type'        => array( 'string', 'array' ),
				'items'       => array( 'type' => 'string' ),
				'description' => 'Comparison value or list of allowed values.',
			),
		),
		array( 'field', 'op' )
	);
}

/**
 * Schema for a database view sort rule.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_databases_sort_rule_schema(): array {
	return wp_mem_mcp_object(
		array(
			'field'     => wp_mem_mcp_string( 'Field ID or system attribute (title, id, createdAt, modifiedAt).' ),
			'direction' => wp_mem_mcp_string( 'Sort direction.', array( 'asc', 'desc' ) ),
		),
		array( 'field', 'direction' )
	);
}

/**
 * Schema for a saved database view in output payloads.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_databases_view_schema(): array {
	$layouts = array( 'table', 'list', 'grid', 'board', 'calendar' );
	return wp_mem_mcp_object(
		array(
			'id'              => wp_mem_mcp_string( 'Saved view identifier.' ),
			'name'            => wp_mem_mcp_string( 'Saved view label.' ),
			'link'            => wp_mem_mcp_string( 'Direct wp-mem workspace URL for opening this saved view.' ),
			'layout'          => wp_mem_mcp_string( 'Configured layout mode.', $layouts ),
			'effectiveLayout' => wp_mem_mcp_string( 'Resolved layout mode compatible with the current schema.', $layouts ),
			'visibility'      => wp_mem_mcp_string( 'Whether the view is shared with all database readers or private to its owner.', array( 'shared', 'private' ) ),
			'ownerId'         => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => 'User ID of the view creator.',
			),
			'groupBy'         => wp_mem_mcp_string( 'Optional field ID used for grouping rows.' ),
			'statusField'     => wp_mem_mcp_string( 'Status field ID used by board views.' ),
			'dateField'       => wp_mem_mcp_string( 'Date field ID used by calendar views.' ),
			'sort'            => wp_mem_mcp_list( wp_mem_mcp_databases_sort_rule_schema() ) + array(
				'description' => 'Ordered sort rules applied by this view.',
			),
			'filters'         => wp_mem_mcp_list( wp_mem_mcp_databases_filter_rule_schema() ) + array(
				'description' => 'Saved filter rules applied by this view.',
			),
			'visibleFields'   => wp_mem_mcp_list( wp_mem_mcp_string( 'Visible field ID.' ) ) + array(
				'description' => 'Ordered field IDs displayed in this view.',
			),
			'pageSize'        => wp_mem_mcp_id( 'Number of records per page.' ),
		),
		array( 'id', 'name', 'layout', 'visibility' )
	);
}

/**
 * Schema for a quick filter preset in database output payloads.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_databases_preset_schema(): array {
	return wp_mem_mcp_object(
		array(
			'id'      => wp_mem_mcp_string( 'Preset identifier.' ),
			'name'    => wp_mem_mcp_string( 'Preset display label.' ),
			'filters' => wp_mem_mcp_list( wp_mem_mcp_databases_filter_rule_schema() ) + array(
				'description' => 'Filter rules applied when this preset is activated.',
			),
		),
		array( 'id', 'name', 'filters' )
	);
}

/**
 * Schema for a database entry template.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_databases_template_schema(): array {
	return wp_mem_mcp_object(
		array(
			'id'          => wp_mem_mcp_string( 'Template identifier (e.g. tpl_xxxxxxxx).' ),
			'dbId'        => wp_mem_mcp_id( 'Owning database ID.' ),
			'name'        => wp_mem_mcp_string( 'Template display name.' ),
			'description' => wp_mem_mcp_string( 'Short description of the template.' ),
			'fields'      => wp_mem_mcp_databases_fields_map_schema( 'Validated default field values applied when creating a record from this template.' ),
			'content'     => wp_mem_mcp_string( 'Sanitized HTML or WordPress block body applied to new records created from this template.' ),
		),
		array( 'id', 'dbId', 'name', 'fields', 'content' )
	);
}

/**
 * Schema for a formatted database object.
 *
 * @param bool $include_count Whether recordCount is expected.
 * @return array<string, mixed>
 */
function wp_mem_mcp_databases_database_schema( bool $include_count = false ): array {
	$properties = array(
		'id'              => wp_mem_mcp_id( 'Database post ID.' ),
		'title'           => wp_mem_mcp_string( 'Database title.' ),
		'titleColumn'     => wp_mem_mcp_string( 'Display header for the primary title column (defaults to Title or the imported CSV first header).' ),
		'titleFieldId'    => wp_mem_mcp_string( 'Schema field ID mapped to the primary title column when typed (empty string when title is stored only in post_title).' ),
		'postStatus'      => wp_mem_mcp_string( 'Stored WordPress status. publish means shared within the workspace, never on the public website.' ),
		'slug'            => wp_mem_mcp_string( 'Database post slug.' ),
		'description'     => wp_mem_mcp_string( 'Plain-text database description.' ),
		'canEdit'         => array(
			'type'        => 'boolean',
			'description' => 'Whether the signed-in user can edit this database definition and schema.',
		),
		'canCreateRecord' => array(
			'type'        => 'boolean',
			'description' => 'Whether the signed-in user can create new records in this database.',
		),
		'fields'          => wp_mem_mcp_list( wp_mem_mcp_databases_field_def_schema( false ) ) + array(
			'description' => 'Ordered typed field definitions for this database.',
		),
		'schemaVersion'   => wp_mem_mcp_id( 'Monotonic schema version used for optimistic concurrency on schema updates.' ),
		'views'           => wp_mem_mcp_list( wp_mem_mcp_databases_view_schema() ) + array(
			'description' => 'Saved views visible to the signed-in user.',
		),
		'defaultViewId'   => wp_mem_mcp_string( 'Default shared view ID for this database.' ),
		'presets'         => wp_mem_mcp_list( wp_mem_mcp_databases_preset_schema() ) + array(
			'description' => 'Quick filter presets configured on this database.',
		),
		'templates'       => wp_mem_mcp_list( wp_mem_mcp_databases_template_schema() ) + array(
			'description' => 'Reusable entry templates configured on this database.',
		),
		'link'            => wp_mem_mcp_string( 'Direct wp-mem workspace URL for opening this database as its own page.' ),
		'recordCount'     => array(
			'type'        => 'integer',
			'minimum'     => 0,
			'description' => 'Count of records in this database readable by the signed-in user.',
		),
	);

	$required = array( 'id', 'title', 'postStatus', 'slug', 'description', 'canEdit', 'canCreateRecord', 'fields', 'schemaVersion', 'views', 'defaultViewId', 'presets', 'templates', 'link' );
	if ( $include_count ) {
		$required[] = 'recordCount';
	}

	return wp_mem_mcp_object( $properties, $required );
}

/**
 * Schema for a formatted database record object.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_databases_record_schema(): array {
	return wp_mem_mcp_object(
		array(
			'id'                => wp_mem_mcp_id( 'Record page post ID.' ),
			'dbId'              => wp_mem_mcp_id( 'Owning database post ID.' ),
			'title'             => wp_mem_mcp_string( 'Record page title.' ),
			'postStatus'        => wp_mem_mcp_string( 'Stored WordPress status. publish means shared with database readers, never on the public website.' ),
			'canEdit'           => array(
				'type'        => 'boolean',
				'description' => 'Whether the signed-in user can edit this record.',
			),
			'fields'            => wp_mem_mcp_databases_fields_map_schema( 'Typed field values normalized against the database schema and permission-filtered for relation targets.' ),
			'resolvedRelations' => array(
				'type'                 => 'object',
				'description'          => 'Permission-filtered {id, title} summaries for each relation field on this record.',
				'additionalProperties' => wp_mem_mcp_list(
					wp_mem_mcp_object(
						array(
							'id'    => wp_mem_mcp_id( 'Related record page ID.' ),
							'title' => wp_mem_mcp_string( 'Related record title.' ),
						),
						array( 'id', 'title' )
					)
				),
			),
			'creator'           => wp_mem_mcp_databases_user_ref_schema( 'Server-managed original record creator.' ),
			'lastEditor'        => wp_mem_mcp_databases_user_ref_schema( 'Server-managed most recent editor.' ),
			'createdAt'         => wp_mem_mcp_string( 'UTC creation timestamp.' ),
			'modifiedAt'        => wp_mem_mcp_string( 'UTC last-modified timestamp.' ),
			'revision'          => wp_mem_mcp_id( 'Monotonic record revision required for optimistic concurrency on updates.' ),
			'searchText'        => wp_mem_mcp_string( 'Plain-text body extracted for search.' ),
			'preview'           => wp_mem_mcp_string( 'Short plain-text excerpt of the record page body.' ),
			'content'           => wp_mem_mcp_string( 'Full HTML or WordPress block content of the record page body.' ),
		),
		array( 'id', 'dbId', 'title', 'postStatus', 'canEdit', 'fields', 'resolvedRelations', 'creator', 'lastEditor', 'createdAt', 'modifiedAt', 'revision', 'preview' )
	);
}

/**
 * Schema for pagination metadata returned by database reads.
 *
 * @return array<string, mixed>
 */
function wp_mem_mcp_databases_pagination_schema(): array {
	return wp_mem_mcp_object(
		array(
			'page'       => wp_mem_mcp_id( 'Current page number (1-indexed).' ),
			'perPage'    => wp_mem_mcp_id( 'Maximum records per page.' ),
			'total'      => array(
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => 'Total accessible matching records.',
			),
			'totalPages' => wp_mem_mcp_id( 'Total available pages.' ),
			'hasMore'    => array(
				'type'        => 'boolean',
				'description' => 'Whether additional pages follow the current page.',
			),
			'lanes'      => wp_mem_mcp_list(
				wp_mem_mcp_object(
					array(
						'key'        => wp_mem_mcp_string( 'Lane label.' ),
						'page'       => wp_mem_mcp_id( 'Current lane page.' ),
						'total'      => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'description' => 'Total accessible records in this lane.',
						),
						'totalPages' => wp_mem_mcp_id( 'Total pages in this lane.' ),
					),
					array( 'key', 'page', 'total', 'totalPages' )
				)
			) + array(
				'description' => 'Per-lane pagination metadata for board and calendar layouts.',
			),
		),
		array( 'page', 'perPage', 'total', 'totalPages', 'hasMore', 'lanes' )
	);
}

/**
 * Permission check for database-level operations using wp-mem's per-object access model.
 *
 * @param int    $db_id Database ID.
 * @param string $mode  read|edit|delete|create_record.
 * @return bool
 */
function wp_mem_mcp_databases_permission_db( int $db_id, string $mode = 'read' ): bool {
	$db = $db_id > 0 ? get_post( $db_id ) : null;
	if ( ! ( $db instanceof WP_Post ) || 'wp_mem_db' !== $db->post_type || 'trash' === $db->post_status ) {
		return false;
	}
	if ( 'edit' === $mode ) {
		return wp_mem_databases_can_edit_post( $db );
	}
	if ( 'delete' === $mode ) {
		return wp_mem_databases_can_edit_post( $db ) && current_user_can( 'delete_post', $db->ID );
	}
	if ( 'create_record' === $mode ) {
		return wp_mem_databases_can_create_record( $db );
	}
	return wp_mem_databases_can_read_post( $db );
}

/**
 * Permission check for database record read/edit operations enforcing database ownership.
 *
 * @param int    $db_id     Database ID.
 * @param int    $record_id Record post ID.
 * @param string $mode      read|edit.
 * @return bool
 */
function wp_mem_mcp_databases_permission_record( int $db_id, int $record_id, string $mode = 'read' ): bool {
	if ( ! wp_mem_mcp_databases_permission_db( $db_id, 'read' ) ) {
		return false;
	}

	$post = $record_id > 0 ? get_post( $record_id ) : null;
	if ( ! ( $post instanceof WP_Post )
		|| ! in_array( $post->post_type, array( 'page', 'wp_mem_record' ), true )
		|| (int) get_post_meta( $record_id, '_wp_mem_db', true ) !== $db_id ) {
		return false;
	}

	return 'edit' === $mode
		? wp_mem_databases_can_edit_post( $post )
		: wp_mem_databases_can_read_post( $post );
}

/**
 * Pre-flight validation and two-sided permission checks for relation fields in a schema.
 *
 * Ensures target databases are accessible, creating a reciprocal field requires edit
 * access on the target database, and explicit reciprocalFieldId references exist.
 *
 * @param array<int, mixed> $fields       Proposed schema field definitions.
 * @param int               $source_db_id Existing database ID (0 when creating).
 * @return true|WP_Error
 */
function wp_mem_mcp_databases_check_schema_relations( array $fields, int $source_db_id = 0 ) {
	foreach ( $fields as $item ) {
		if ( ! is_array( $item ) ) {
			continue;
		}
		$type = strtolower( sanitize_key( (string) ( $item['type'] ?? 'text' ) ) );
		if ( 'relation' !== $type ) {
			continue;
		}

		$target_db   = (int) ( $item['targetDb'] ?? 0 );
		$target_post = $target_db > 0 ? get_post( $target_db ) : null;
		if ( ! ( $target_post instanceof WP_Post ) || 'wp_mem_db' !== $target_post->post_type || ! wp_mem_databases_can_read_post( $target_post ) ) {
			return new WP_Error(
				'invalid_relation_target',
				__( 'Relation fields require an accessible target database.', 'wp-mem' ),
				array( 'status' => 422 )
			);
		}

		$reciprocal_name = trim( (string) ( $item['reciprocalName'] ?? '' ) );
		$reciprocal_id   = wp_mem_databases_sanitize_id( (string) ( $item['reciprocalFieldId'] ?? '' ) );

		if ( '' !== $reciprocal_name && '' === $reciprocal_id && ! wp_mem_databases_can_edit_post( $target_post ) ) {
			return new WP_Error(
				'wp_mem_reciprocal_forbidden',
				__( 'You do not have permission to add a reciprocal relation field on the target database.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}

		if ( '' !== $reciprocal_id ) {
			$target_schema = wp_mem_databases_schema_map( wp_mem_databases_get_schema( $target_db ) );
			if ( ! isset( $target_schema[ $reciprocal_id ] ) || 'relation' !== ( $target_schema[ $reciprocal_id ]['type'] ?? '' ) ) {
				return new WP_Error(
					'invalid_reciprocal_field',
					__( 'The specified reciprocal field does not exist on the target database.', 'wp-mem' ),
					array( 'status' => 422 )
				);
			}
			if ( $source_db_id > 0 && (int) ( $target_schema[ $reciprocal_id ]['targetDb'] ?? 0 ) !== $source_db_id ) {
				return new WP_Error(
					'invalid_reciprocal_field',
					__( 'The specified reciprocal field points to a different database.', 'wp-mem' ),
					array( 'status' => 422 )
				);
			}
		}
	}

	return true;
}

/**
 * Filter any inaccessible relation target IDs out of template defaults for the current user.
 *
 * @param int                              $db_id     Database ID.
 * @param array<int, array<string, mixed>> $templates Saved templates.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_mcp_databases_filter_templates_for_reader( int $db_id, array $templates ): array {
	$schema_map = wp_mem_databases_schema_map( wp_mem_databases_get_schema( $db_id ) );
	$filtered   = array();

	foreach ( $templates as $tpl ) {
		if ( ! is_array( $tpl ) ) {
			continue;
		}
		if ( is_array( $tpl['fields'] ?? null ) ) {
			foreach ( $tpl['fields'] as $fid => $val ) {
				if ( isset( $schema_map[ $fid ] ) && 'relation' === ( $schema_map[ $fid ]['type'] ?? '' ) && is_array( $val ) ) {
					$target_db = (int) ( $schema_map[ $fid ]['targetDb'] ?? 0 );
					$visible   = array();
					foreach ( $val as $tid ) {
						$tid   = (int) $tid;
						$tpost = $tid > 0 ? get_post( $tid ) : null;
						if ( $tpost instanceof WP_Post
							&& in_array( $tpost->post_type, array( 'page', 'wp_mem_record' ), true )
							&& (int) get_post_meta( $tid, '_wp_mem_db', true ) === $target_db
							&& wp_mem_databases_can_read_post( $tpost ) ) {
							$visible[] = $tid;
						}
					}
					$tpl['fields'][ $fid ] = $visible;
				}
			}
		}
		$filtered[] = $tpl;
	}

	return $filtered;
}

/**
 * Filter inaccessible relation target IDs out of template defaults embedded in a database payload.
 *
 * @param array<string, mixed> $database Formatted database payload.
 * @return array<string, mixed>
 */
function wp_mem_mcp_databases_sanitize_database_payload( array $database ): array {
	$db_id = (int) ( $database['id'] ?? 0 );
	if ( $db_id > 0 && isset( $database['templates'] ) && is_array( $database['templates'] ) ) {
		$database['templates'] = wp_mem_mcp_databases_filter_templates_for_reader( $db_id, $database['templates'] );
	}
	return $database;
}

/**
 * Both reads and writes can return a complete database or its templates.
 * Apply the caller's current relation visibility to the response only.
 *
 * @return array|WP_Error
 */
function wp_mem_mcp_databases_request( string $method, string $path, array $params = array(), int $template_db_id = 0 ) {
	$result = wp_mem_mcp_request( $method, $path, $params );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	if ( isset( $result['databases'] ) ) {
		$result['databases'] = array_map( 'wp_mem_mcp_databases_sanitize_database_payload', $result['databases'] );
	}
	if ( isset( $result['database'] ) && is_array( $result['database'] ) ) {
		$result['database'] = wp_mem_mcp_databases_sanitize_database_payload( $result['database'] );
	}
	if ( $template_db_id && isset( $result['templates'] ) ) {
		$result['templates'] = wp_mem_mcp_databases_filter_templates_for_reader( $template_db_id, $result['templates'] );
	}
	return $result;
}

/**
 * Execute create-database with two-sided reciprocal relation verification and pairing.
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_databases_create_database( array $input ) {
	$needs_reciprocal_pair = false;
	if ( ! empty( $input['fields'] ) && is_array( $input['fields'] ) ) {
		$rel_check = wp_mem_mcp_databases_check_schema_relations( $input['fields'], 0 );
		if ( is_wp_error( $rel_check ) ) {
			return $rel_check;
		}
		foreach ( $input['fields'] as $field ) {
			if ( is_array( $field )
				&& 'relation' === ( $field['type'] ?? '' )
				&& '' !== trim( (string) ( $field['reciprocalName'] ?? '' ) )
				&& '' === trim( (string) ( $field['reciprocalFieldId'] ?? '' ) ) ) {
				$needs_reciprocal_pair = true;
				break;
			}
		}
	}

	$input['visibility'] ??= 'private';
	$created = wp_mem_mcp_databases_request( 'POST', '/databases', $input );
	if ( is_wp_error( $created ) || ! $needs_reciprocal_pair ) {
		return $created;
	}

	$db_id = (int) ( $created['database']['id'] ?? 0 );
	if ( $db_id <= 0 ) {
		return $created;
	}

	return wp_mem_mcp_databases_request(
		'PATCH',
		'/databases/' . $db_id,
		array(
			'fields'        => $input['fields'],
			'schemaVersion' => (int) ( $created['database']['schemaVersion'] ?? 1 ),
		)
	);
}

/**
 * Execute update-database requiring schemaVersion for schema edits and checking both ends of reciprocal relations.
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_databases_update_database( array $input ) {
	$db_id = (int) $input['databaseId'];
	$body  = $input;
	unset( $body['databaseId'] );

	if ( empty( $body ) || ( 1 === count( $body ) && array_key_exists( 'schemaVersion', $body ) ) ) {
		return new WP_Error(
			'empty_update',
			__( 'Provide at least one of title, description, fields or defaultViewId to update.', 'wp-mem' ),
			array( 'status' => 422 )
		);
	}

	if ( array_key_exists( 'fields', $body ) ) {
		if ( ! isset( $body['schemaVersion'] ) ) {
			return new WP_Error(
				'schema_version_required',
				__( 'Provide the current schemaVersion when updating database fields.', 'wp-mem' ),
				array( 'status' => 422 )
			);
		}
		if ( (int) $body['schemaVersion'] !== wp_mem_schema_version( $db_id ) ) {
			return new WP_Error(
				'stale_schema',
				__( 'The database properties have changed. Reload before saving.', 'wp-mem' ),
				array( 'status' => 409 )
			);
		}
		$rel_check = wp_mem_mcp_databases_check_schema_relations( $body['fields'], $db_id );
		if ( is_wp_error( $rel_check ) ) {
			return $rel_check;
		}
	}

	return wp_mem_mcp_databases_request( 'PATCH', '/databases/' . $db_id, $body );
}

/**
 * Execute create-record stripping path keys from the JSON body.
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_databases_create_record( array $input ) {
	$db_id = (int) $input['databaseId'];
	$body  = $input;
	unset( $body['databaseId'] );
	$body['visibility'] ??= 'private';

	return wp_mem_mcp_databases_request( 'POST', '/databases/' . $db_id . '/records', $body );
}

/**
 * Execute update-record enforcing non-empty patch and optimistic revision concurrency.
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_databases_update_record( array $input ) {
	$db_id     = (int) $input['databaseId'];
	$record_id = (int) $input['recordId'];
	$body      = $input;
	unset( $body['databaseId'], $body['recordId'] );

	if ( ! array_key_exists( 'title', $body ) && ! array_key_exists( 'content', $body ) && ! array_key_exists( 'fields', $body ) ) {
		return new WP_Error(
			'empty_update',
			__( 'Provide at least one of title, content or fields to update.', 'wp-mem' ),
			array( 'status' => 422 )
		);
	}

	return wp_mem_mcp_databases_request( 'PATCH', '/databases/' . $db_id . '/records/' . $record_id, $body );
}

/**
 * Execute list-relation-options forwarding optional title search query.
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_databases_list_relation_options( array $input ) {
	$db_id = (int) $input['databaseId'];
	$query = array();
	if ( isset( $input['search'] ) && '' !== (string) $input['search'] ) {
		$query['search'] = (string) $input['search'];
	}

	return wp_mem_mcp_databases_request( 'GET', '/databases/' . $db_id . '/relation-options', $query );
}

/**
 * Execute list-database-templates using wp-mem's local database access and template storage.
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_databases_list_templates( array $input ) {
	$db = wp_mem_databases_load_db_or_error( (int) $input['databaseId'], 'read' );
	if ( is_wp_error( $db ) ) {
		return $db;
	}

	$templates = wp_mem_mcp_databases_filter_templates_for_reader(
		(int) $db->ID,
		wp_mem_databases_get_templates( $db->ID )
	);

	return array(
		'databaseId' => (int) $db->ID,
		'canEdit'    => wp_mem_databases_can_edit_post( $db ),
		'templates'  => $templates,
	);
}

/**
 * Execute create-database-template stripping databaseId from the JSON body.
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_databases_create_template( array $input ) {
	$db_id = (int) $input['databaseId'];
	$body  = $input;
	unset( $body['databaseId'] );

	return wp_mem_mcp_databases_request( 'POST', '/databases/' . $db_id . '/templates', $body, $db_id );
}

/**
 * Execute delete-database-template validating templateId before building the route path.
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_databases_delete_template( array $input ) {
	$db_id       = (int) $input['databaseId'];
	$template_id = (string) $input['templateId'];

	if ( ! preg_match( '/^[a-zA-Z0-9_-]+$/D', $template_id ) ) {
		return new WP_Error(
			'invalid_template_id',
			__( 'Template identifier contains invalid characters.', 'wp-mem' ),
			array( 'status' => 422 )
		);
	}

	return wp_mem_mcp_databases_request( 'DELETE', '/databases/' . $db_id . '/templates/' . $template_id, array(), $db_id );
}

wp_mem_mcp_register(
	'list-databases',
	array( 42 ),
	'List databases',
	'List all private workspace databases readable by the signed-in user, including schema definitions, visible views, templates, workspace links, accessible record counts and whether the user can create databases. Excludes unauthorized or trashed databases.',
	'read',
	array(),
	array(),
	static fn() => wp_mem_mcp_databases_request( 'GET', '/databases' ),
	null,
	array(
		'databases' => wp_mem_mcp_list( wp_mem_mcp_databases_database_schema( true ) ) + array(
			'description' => 'Readable workspace databases ordered by title.',
		),
		'canCreate' => array(
			'type'        => 'boolean',
			'description' => 'Whether the signed-in user can create new databases.',
		),
	)
);

wp_mem_mcp_register(
	'create-database',
	array( 41, 42, 54, 55 ),
	'Create a database',
	'Create a database with optional layout, typed fields and reciprocal relations. Defaults to private. Choose workspace to share with signed-in readers. Neither choice publishes to the website. Without page publishing rights the database is a draft. Check database.postStatus for the stored status.',
	'write',
	array(
		'title'       => wp_mem_mcp_string( 'Name of the new workspace database.' ),
		'visibility'  => wp_mem_databases_creation_visibility_schema( 'private' ),
		'description' => wp_mem_mcp_string( 'Optional description shown on the database page.' ),
		'layout'      => wp_mem_mcp_string( 'Preferred initial default view layout.', array( 'table', 'list', 'grid', 'board', 'calendar' ) ),
		'fields'      => wp_mem_mcp_list( wp_mem_mcp_databases_field_def_schema( true ) ) + array(
			'description' => 'Optional list of typed field definitions. Uses the default workspace schema when omitted.',
		),
	),
	array( 'title' ),
	'wp_mem_mcp_databases_create_database',
	static fn() => wp_mem_databases_can_create_db(),
	array(
		'database' => wp_mem_mcp_databases_database_schema( true ),
	)
);

/**
 * Permission check for reading a database, enforcing private view ownership when viewId is provided (#42).
 *
 * @param array<string, mixed> $input Ability input.
 * @return bool|WP_Error
 */
function wp_mem_mcp_databases_can_read_database_view( array $input ) {
	$db_id = (int) ( $input['databaseId'] ?? 0 );
	if ( ! wp_mem_mcp_databases_permission_db( $db_id, 'read' ) ) {
		return false;
	}
	$view_id = trim( (string) ( $input['viewId'] ?? '' ) );
	if ( '' !== $view_id && wp_mem_databases_is_safe_view_id( $view_id ) ) {
		$all_views = wp_mem_databases_get_all_views( $db_id, wp_mem_databases_get_schema( $db_id ) );
		foreach ( $all_views as $candidate ) {
			if ( (string) ( $candidate['id'] ?? '' ) === $view_id ) {
				if ( 'private' === (string) ( $candidate['visibility'] ?? 'shared' ) && (int) ( $candidate['ownerId'] ?? 0 ) !== get_current_user_id() ) {
					return new WP_Error(
						'wp_mem_view_forbidden',
						__( 'You do not have access to this private view.', 'wp-mem' ),
						array( 'status' => 403 )
					);
				}
				break;
			}
		}
	}
	return true;
}

/**
 * Execute get-database with optional strict saved-view selection (#42).
 *
 * @param array<string, mixed> $input Validated input.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_mcp_databases_get_database( array $input ) {
	$db_id   = (int) $input['databaseId'];
	$view_id = trim( (string) ( $input['viewId'] ?? '' ) );
	$params  = array();

	if ( '' !== $view_id ) {
		if ( ! wp_mem_databases_is_safe_view_id( $view_id ) ) {
			return new WP_Error(
				'invalid_view_id',
				__( 'Invalid view identifier.', 'wp-mem' ),
				array( 'status' => 422 )
			);
		}
		$db = wp_mem_databases_load_db_or_error( $db_id, 'read' );
		if ( is_wp_error( $db ) ) {
			return $db;
		}
		$matched = null;
		foreach ( wp_mem_databases_get_all_views( $db->ID, wp_mem_databases_get_schema( $db->ID ) ) as $candidate ) {
			if ( (string) ( $candidate['id'] ?? '' ) === $view_id ) {
				$matched = $candidate;
				break;
			}
		}
		if ( null === $matched ) {
			return new WP_Error(
				'wp_mem_view_not_found',
				__( 'View not found in this database.', 'wp-mem' ),
				array( 'status' => 404 )
			);
		}
		if ( 'private' === (string) ( $matched['visibility'] ?? 'shared' ) && (int) ( $matched['ownerId'] ?? 0 ) !== get_current_user_id() ) {
			return new WP_Error(
				'wp_mem_view_forbidden',
				__( 'You do not have access to this private view.', 'wp-mem' ),
				array( 'status' => 403 )
			);
		}
		$params['viewId'] = $view_id;
	}

	return wp_mem_mcp_databases_request( 'GET', '/databases/' . $db_id, $params );
}

wp_mem_mcp_register(
	'get-database',
	array( 40, 41, 42 ),
	'Get a database',
	'Read a workspace database definition by ID, optionally selecting a specific accessible saved view by viewId. Returns its typed field schema, schemaVersion, visible saved views with direct workspace links, templates, workspace link, active view records, pagination summary and people directory.',
	'read',
	array(
		'databaseId' => wp_mem_mcp_id( 'ID of the workspace database to read.' ),
		'viewId'     => array(
			'type'        => 'string',
			'maxLength'   => 64,
			'description' => 'Optional accessible saved view ID (for example from a saved view link or view.id). Private views of other users and unknown IDs are rejected.',
		),
	),
	array( 'databaseId' ),
	'wp_mem_mcp_databases_get_database',
	'wp_mem_mcp_databases_can_read_database_view',
	array(
		'database'   => wp_mem_mcp_databases_database_schema( false ),
		'activeView' => wp_mem_mcp_databases_view_schema(),
		'records'    => wp_mem_mcp_list( wp_mem_mcp_databases_record_schema() ) + array(
			'description' => 'Accessible records for the active or default view.',
		),
		'pagination' => wp_mem_mcp_databases_pagination_schema(),
		'people'     => wp_mem_mcp_list( wp_mem_mcp_databases_user_ref_schema() ) + array(
			'description' => 'Minimal workspace user directory ({id, name}) for person fields.',
		),
	)
);

wp_mem_mcp_register(
	'update-database',
	array( 41, 42, 54, 55 ),
	'Update a database',
	'Update a workspace database’s title, description, default shared view or typed field schema (including relation fields and reciprocal relation auto-pairing). Requires schemaVersion when changing fields to reject stale schema writes with HTTP 409, and checks edit permission on the target database before adding a reciprocal field. Returns the updated database.',
	'write',
	array(
		'databaseId'    => wp_mem_mcp_id( 'ID of the workspace database to update.' ),
		'title'         => wp_mem_mcp_string( 'New non-empty database title.' ),
		'description'   => wp_mem_mcp_string( 'New plain-text database description.' ),
		'defaultViewId' => wp_mem_mcp_string( 'ID of a shared view on this database to set as default.' ),
		'schemaVersion' => wp_mem_mcp_id( 'Current schemaVersion from get-database or create-database; required when updating fields to prevent stale overwrites.' ),
		'fields'        => wp_mem_mcp_list( wp_mem_mcp_databases_field_def_schema( true ) ) + array(
			'description' => 'Complete replacement list of typed field definitions for this database.',
		),
	),
	array( 'databaseId' ),
	'wp_mem_mcp_databases_update_database',
	static fn( array $input ) => wp_mem_mcp_databases_permission_db( (int) ( $input['databaseId'] ?? 0 ), 'edit' ),
	array(
		'database' => wp_mem_mcp_databases_database_schema( true ),
	)
);

wp_mem_mcp_register(
	'delete-database',
	array( 42 ),
	'Delete a database',
	'Move a workspace database to the trash while preserving its record pages. Requires delete permission on the database. Returns deleted and id.',
	'delete',
	array(
		'databaseId' => wp_mem_mcp_id( 'ID of the workspace database to move to trash.' ),
	),
	array( 'databaseId' ),
	static fn( array $input ) => wp_mem_mcp_databases_request( 'DELETE', '/databases/' . (int) $input['databaseId'] ),
	static fn( array $input ) => wp_mem_mcp_databases_permission_db( (int) ( $input['databaseId'] ?? 0 ), 'delete' ),
	array(
		'deleted' => array(
			'type'        => 'boolean',
			'description' => 'True when the database was moved to trash.',
		),
		'id'      => wp_mem_mcp_id( 'ID of the trashed database.' ),
	)
);

wp_mem_mcp_register(
	'create-record',
	array( 4, 40, 41, 45, 46, 47, 48, 54, 55, 57 ),
	'Create a database record',
	'Create a record, private by default even in a shared database. Choose workspace to share with database readers. Neither choice publishes to the website. Without page publishing rights the record is a draft. Template defaults override schema defaults and explicit values override both. Checks relation access and reciprocal edit permissions. Check record.postStatus for the stored status.',
	'write',
	array(
		'databaseId' => wp_mem_mcp_id( 'ID of the target workspace database.' ),
		'title'      => wp_mem_mcp_string( 'Title of the new record page.' ),
		'visibility' => wp_mem_databases_creation_visibility_schema( 'private' ),
		'content'    => wp_mem_mcp_string( 'Optional HTML or WordPress block markup for the record page body. Overrides template content when non-empty.' ),
		'templateId' => wp_mem_mcp_string( 'Optional entry template ID belonging to this database. Omit to create a blank record.' ),
		'fields'     => wp_mem_mcp_databases_fields_map_schema( 'Optional map of field IDs to typed values validated against the database schema.' ),
	),
	array( 'databaseId', 'title' ),
	'wp_mem_mcp_databases_create_record',
	static fn( array $input ) => wp_mem_mcp_databases_permission_db( (int) ( $input['databaseId'] ?? 0 ), 'create_record' ),
	array(
		'ok'     => array(
			'type'        => 'boolean',
			'description' => 'True when the record was created.',
		),
		'record' => wp_mem_mcp_databases_record_schema(),
	)
);

wp_mem_mcp_register(
	'get-record',
	array( 4, 40, 41, 54, 55 ),
	'Get a database record',
	'Read a single database record page by databaseId and recordId, returning its typed fields, permission-filtered resolvedRelations, full body content, server-managed creator/lastEditor metadata, revision, parent database definition and people directory. Denies mismatched database IDs and inaccessible records.',
	'read',
	array(
		'databaseId' => wp_mem_mcp_id( 'ID of the database that owns the record.' ),
		'recordId'   => wp_mem_mcp_id( 'ID of the record page to retrieve.' ),
	),
	array( 'databaseId', 'recordId' ),
	static fn( array $input ) => wp_mem_mcp_databases_request(
		'GET',
		'/databases/' . (int) $input['databaseId'] . '/records/' . (int) $input['recordId']
	),
	static fn( array $input ) => wp_mem_mcp_databases_permission_record(
		(int) ( $input['databaseId'] ?? 0 ),
		(int) ( $input['recordId'] ?? 0 ),
		'read'
	),
	array(
		'record'   => wp_mem_mcp_databases_record_schema(),
		'database' => wp_mem_mcp_databases_database_schema( false ),
		'people'   => wp_mem_mcp_list( wp_mem_mcp_databases_user_ref_schema() ) + array(
			'description' => 'Minimal workspace user directory ({id, name}) for person fields.',
		),
	)
);

wp_mem_mcp_register(
	'update-record',
	array( 40, 41, 45, 46, 47, 48, 54, 55 ),
	'Update a database record',
	'Update a database record page’s title, body content and/or typed field values (including relation and reciprocal relation edits). Requires the current revision for optimistic concurrency protection (rejects stale revisions with HTTP 409 without overwriting data), enforces edit permissions on both ends of reciprocal relations atomically, preserves original creator metadata and updates lastEditor and revision. Returns ok and the updated record.',
	'write',
	array(
		'databaseId' => wp_mem_mcp_id( 'ID of the database that owns the record.' ),
		'recordId'   => wp_mem_mcp_id( 'ID of the record page to update.' ),
		'revision'   => wp_mem_mcp_id( 'Current record revision from create-record or get-record; required to prevent overwriting concurrent edits.' ),
		'title'      => wp_mem_mcp_string( 'New non-empty title for the record page.' ),
		'content'    => wp_mem_mcp_string( 'New HTML or WordPress block markup for the record page body.' ),
		'fields'     => wp_mem_mcp_databases_fields_map_schema( 'Partial or full map of field IDs to new validated typed values.' ),
	),
	array( 'databaseId', 'recordId', 'revision' ),
	'wp_mem_mcp_databases_update_record',
	static fn( array $input ) => wp_mem_mcp_databases_permission_record(
		(int) ( $input['databaseId'] ?? 0 ),
		(int) ( $input['recordId'] ?? 0 ),
		'edit'
	),
	array(
		'ok'     => array(
			'type'        => 'boolean',
			'description' => 'True when the record was updated.',
		),
		'record' => wp_mem_mcp_databases_record_schema(),
	)
);

wp_mem_mcp_register(
	'get-record-context',
	array( 40 ),
	'Get record database context',
	'Check whether a readable page or record ID belongs to a workspace database. Returns isRecord along with the owning database definition, structured record fields, metadata and people directory when the page is a readable database record.',
	'read',
	array(
		'recordId' => wp_mem_mcp_id( 'ID of the page or record to inspect.' ),
	),
	array( 'recordId' ),
	static fn( array $input ) => wp_mem_mcp_databases_request( 'GET', '/records/' . (int) $input['recordId'] . '/context' ),
	static function ( array $input ): bool {
		$record_id = (int) ( $input['recordId'] ?? 0 );
		$post      = $record_id > 0 ? get_post( $record_id ) : null;
		return ( $post instanceof WP_Post )
			&& in_array( $post->post_type, array( 'page', 'wp_mem_record' ), true )
			&& wp_mem_databases_can_read_post( $post );
	},
	array(
		'isRecord' => array(
			'type'        => 'boolean',
			'description' => 'True if the page belongs to a readable workspace database.',
		),
		'database' => wp_mem_mcp_databases_database_schema( false ) + array(
			'description' => 'Owning workspace database definition when isRecord is true.',
		),
		'record'   => wp_mem_mcp_databases_record_schema() + array(
			'description' => 'Structured record summary and fields when isRecord is true.',
		),
		'people'   => wp_mem_mcp_list( wp_mem_mcp_databases_user_ref_schema() ) + array(
			'description' => 'Minimal workspace user directory ({id, name}) when isRecord is true.',
		),
	)
);

wp_mem_mcp_register(
	'list-relation-options',
	array( 54, 55 ),
	'List relation target options',
	'Search accessible records inside a target workspace database that can be linked by a relation field. Excludes records the signed-in user cannot read and returns matching {id, title} options.',
	'read',
	array(
		'databaseId' => wp_mem_mcp_id( 'ID of the target database to list linkable records from.' ),
		'search'     => wp_mem_mcp_string( 'Optional case-insensitive substring to filter record titles.' ),
	),
	array( 'databaseId' ),
	'wp_mem_mcp_databases_list_relation_options',
	static fn( array $input ) => wp_mem_mcp_databases_permission_db( (int) ( $input['databaseId'] ?? 0 ), 'read' ),
	array(
		'options' => wp_mem_mcp_list(
			wp_mem_mcp_object(
				array(
					'id'    => wp_mem_mcp_id( 'Accessible record page ID.' ),
					'title' => wp_mem_mcp_string( 'Record title.' ),
				),
				array( 'id', 'title' )
			)
		) + array(
			'description' => 'Accessible candidate records in the target database.',
		),
	)
);

wp_mem_mcp_register(
	'list-database-templates',
	array( 56, 57 ),
	'List database templates',
	'List reusable entry templates defined on a readable workspace database, including each template’s ID, name, description, validated default field values and page body content.',
	'read',
	array(
		'databaseId' => wp_mem_mcp_id( 'ID of the workspace database whose templates should be listed.' ),
	),
	array( 'databaseId' ),
	'wp_mem_mcp_databases_list_templates',
	static fn( array $input ) => wp_mem_mcp_databases_permission_db( (int) ( $input['databaseId'] ?? 0 ), 'read' ),
	array(
		'databaseId' => wp_mem_mcp_id( 'Owning database ID.' ),
		'canEdit'    => array(
			'type'        => 'boolean',
			'description' => 'Whether the signed-in user can create or delete templates on this database.',
		),
		'templates'  => wp_mem_mcp_list( wp_mem_mcp_databases_template_schema() ) + array(
			'description' => 'Saved entry templates for this database.',
		),
	)
);

wp_mem_mcp_register(
	'create-database-template',
	array( 56 ),
	'Create a database template',
	'Save a reusable entry template on a workspace database with a name, optional description, validated default field values and optional HTML/block page body content. Returns the created template and updated template list.',
	'write',
	array(
		'databaseId'  => wp_mem_mcp_id( 'ID of the workspace database to add the template to.' ),
		'name'        => wp_mem_mcp_string( 'Display name of the template.' ),
		'description' => wp_mem_mcp_string( 'Optional short description explaining when to use the template.' ),
		'fields'      => wp_mem_mcp_databases_fields_map_schema( 'Optional map of default field values validated against the database schema.' ),
		'content'     => wp_mem_mcp_string( 'Optional HTML or WordPress block markup applied to new records created from this template.' ),
	),
	array( 'databaseId', 'name' ),
	'wp_mem_mcp_databases_create_template',
	static fn( array $input ) => wp_mem_mcp_databases_permission_db( (int) ( $input['databaseId'] ?? 0 ), 'edit' ),
	array(
		'template'  => wp_mem_mcp_databases_template_schema(),
		'templates' => wp_mem_mcp_list( wp_mem_mcp_databases_template_schema() ) + array(
			'description' => 'All saved entry templates for this database.',
		),
	)
);

wp_mem_mcp_register(
	'delete-database-template',
	array( 56 ),
	'Delete a database template',
	'Delete a saved entry template from a workspace database without changing any existing records previously created from it. Returns the remaining templates list.',
	'delete',
	array(
		'databaseId' => wp_mem_mcp_id( 'ID of the workspace database owning the template.' ),
		'templateId' => wp_mem_mcp_string( 'Identifier of the template to delete (e.g. tpl_xxxxxxxx).' ) + array(
			'pattern' => '^[a-zA-Z0-9_-]+$',
		),
	),
	array( 'databaseId', 'templateId' ),
	'wp_mem_mcp_databases_delete_template',
	static fn( array $input ) => wp_mem_mcp_databases_permission_db( (int) ( $input['databaseId'] ?? 0 ), 'edit' ),
	array(
		'templates' => wp_mem_mcp_list( wp_mem_mcp_databases_template_schema() ) + array(
			'description' => 'Remaining saved entry templates for this database.',
		),
	)
);
