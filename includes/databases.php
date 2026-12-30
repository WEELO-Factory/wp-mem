<?php
/**
 * WordPress workspace database management (#85, #4, #40–58).
 *
 * Registers the private wp_mem_db custom post type, scoped wp-mem/v1 REST endpoints,
 * per-object permission checks, schema/field validation, reciprocal relations,
 * named views, templates, presets, pagination, and the wp-mem/database dynamic block.
 *
 * @package wp-mem
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/shared.php';
if ( ! function_exists( 'wp_mem_lock_acquire' ) && is_file( __DIR__ . '/locks.php' ) ) {
	require_once __DIR__ . '/locks.php';
}

add_action( 'init', 'wp_mem_databases_register_types_and_block' );
add_action( 'rest_api_init', 'wp_mem_databases_register_rest_routes' );


function wp_mem_databases_register_types_and_block(): void {
	register_post_type(
		'wp_mem_db',
		array(
			'labels'          => array(
				'name'          => __( 'Databases', 'wp-mem' ),
				'singular_name' => __( 'Database', 'wp-mem' ),
			),
			'public'          => false,
			'show_ui'         => false,
			'show_in_menu'    => false,
			'show_in_rest'    => false,
			'has_archive'     => false,
			'rewrite'         => false,
			'query_var'       => false,
			'capability_type' => 'page',
			'map_meta_cap'    => true,
			'supports'        => array( 'title', 'editor', 'author', 'revisions' ),
		)
	);

	register_post_meta(
		'wp_mem_record',
		'_wp_mem_db',
		array(
			'type'          => 'integer',
			'single'        => true,
			'show_in_rest'  => false,
			'auth_callback' => 'wp_mem_databases_meta_auth_callback',
		)
	);

	register_post_meta(
		'wp_mem_record',
		'_wp_mem_fields',
		array(
			'type'          => 'object',
			'single'        => true,
			'show_in_rest'  => false,
			'auth_callback' => 'wp_mem_databases_meta_auth_callback',
		)
	);

	if ( function_exists( 'register_block_type' ) ) {
		$editor_script = null;
		if ( defined( 'WP_MEM_URL' ) && defined( 'WP_MEM_DIR' ) && file_exists( WP_MEM_DIR . 'assets/admin/databases-block.js' ) ) {
			wp_register_script(
				'wp-mem-databases-block',
				WP_MEM_URL . 'assets/admin/databases-block.js',
				array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-api-fetch', 'wp-i18n' ),
				(string) filemtime( WP_MEM_DIR . 'assets/admin/databases-block.js' ),
				true
			);
			$editor_script = 'wp-mem-databases-block';
		}

		register_block_type(
			'wp-mem/database',
			array(
				'api_version'     => 3,
				'title'           => __( 'Workspace Database', 'wp-mem' ),
				'category'        => 'widgets',
				'icon'            => 'database',
				'description'     => __( 'Embed a live database or linked saved view inside a page.', 'wp-mem' ),
				'editor_script'   => $editor_script,
				'render_callback' => 'wp_mem_databases_render_block',
				'attributes'      => array(
					'databaseId' => array(
						'type'    => 'integer',
						'default' => 0,
					),
					'viewId'     => array(
						'type'    => 'string',
						'default' => '',
					),
					'layout'     => array(
						'type'    => 'string',
						'default' => '',
					),
					'perPage'    => array(
						'type'    => 'integer',
						'default' => 25,
					),
				),
			)
		);
	}
}

/**
 * Auth callback for database record post meta.
 *
 * @param bool   $allowed  Whether allowed.
 */
function wp_mem_databases_meta_auth_callback( bool $allowed, string $meta_key, int $post_id ): bool {
	$post = get_post( (int) $post_id );
	return wp_mem_databases_can_edit_post( $post );
}

/**
 * Check optional sharing grant helper (#86) if installed.
 *
 * @param string $level   read|comment|edit.
 */
function wp_mem_databases_sharing_allows( int $post_id, string $level = 'read' ): bool {
	return function_exists( 'wp_mem_sharing_can' ) && (bool) wp_mem_sharing_can( (int) $post_id, $level );
}

/**
 * Check whether the current user may read a wp_mem_db container.
 * Enforces post type, status, password protection, core caps and sharing grants.
 *
 * @param WP_Post|int|null $post Post object or ID.
 */
function wp_mem_databases_can_read( mixed $post ): bool {
	if ( is_numeric( $post ) ) {
		$post = get_post( (int) $post );
	}
	if ( ! ( $post instanceof WP_Post ) || 'wp_mem_db' !== $post->post_type ) {
		return false;
	}
	if ( in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
		return false;
	}
	if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
		return false;
	}

	if ( ! empty( $post->post_password ) ) {
		return current_user_can( 'edit_post', $post->ID );
	}

	if ( 'publish' === $post->post_status ) {
		return current_user_can( 'read_post', $post->ID )
			|| current_user_can( 'edit_post', $post->ID )
			|| wp_mem_databases_sharing_allows( $post->ID, 'read' );
	}

	if ( 'private' === $post->post_status ) {
		return current_user_can( 'read_post', $post->ID )
			|| current_user_can( 'edit_post', $post->ID )
			|| wp_mem_databases_sharing_allows( $post->ID, 'read' );
	}

	if ( in_array( $post->post_status, array( 'draft', 'pending', 'future' ), true ) ) {
		return current_user_can( 'edit_post', $post->ID )
			|| wp_mem_databases_sharing_allows( $post->ID, 'read' );
	}

	return false;
}

/**
 * Check whether the current user may edit a wp_mem_db or page post.
 *
 * @param WP_Post|int|null $post Post object or ID.
 */
function wp_mem_databases_can_edit_post( mixed $post ): bool {
	if ( is_numeric( $post ) ) {
		$post = get_post( (int) $post );
	}
	if ( ! ( $post instanceof WP_Post ) ) {
		return false;
	}
	if ( ! in_array( $post->post_type, array( 'wp_mem_db', 'page', 'wp_mem_record' ), true ) ) {
		return false;
	}
	if ( in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
		return false;
	}
	if ( ! is_user_logged_in() ) {
		return false;
	}
	if ( ! empty( $post->post_password ) ) {
		return current_user_can( 'edit_post', $post->ID );
	}
	if ( function_exists( 'wp_mem_permissions_record_db_id' ) && wp_mem_permissions_record_db_id( $post ) !== 0 ) {
		if ( ! function_exists( 'wp_mem_record_has_parent_access' ) || ! wp_mem_record_has_parent_access( $post->ID, get_current_user_id() ) ) {
			return false;
		}
		if ( function_exists( 'wp_mem_permissions_can_edit_record' ) && wp_mem_permissions_can_edit_record( $post ) ) {
			return true;
		}
	}

	return current_user_can( 'edit_post', $post->ID )
		|| wp_mem_databases_sharing_allows( $post->ID, 'edit' );
}


function wp_mem_databases_can_create_db(): bool {
	return is_user_logged_in() && current_user_can( 'edit_pages' );
}

/**
 * Check whether current user can create a record inside a database.
 *
 * @param WP_Post $db_post Database post.
 */
function wp_mem_databases_can_create_record( WP_Post $db_post ): bool {
	if ( ! wp_mem_databases_can_read( $db_post ) ) {
		return false;
	}
	return wp_mem_databases_can_edit_post( $db_post );
}


function wp_mem_databases_creation_visibility_schema( string $default ): array {
	return array(
		'type'        => 'string',
		'enum'        => array( 'private', 'workspace' ),
		'default'     => $default,
		'description' => 'Private uses WordPress private page permissions. Workspace shares with signed-in readers who have database access. Neither publishes to the website. Without permission to publish pages, both choices save a draft.',
	);
}


function wp_mem_databases_creation_status( mixed $visibility ): string {
	if ( ! current_user_can( 'publish_pages' ) ) {
		return 'draft';
	}
	return 'workspace' === $visibility ? 'publish' : 'private';
}


function wp_mem_databases_rest_auth(): bool|WP_Error {
	if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
		return new WP_Error(
			'wp_mem_unauthorized',
			__( 'You must be signed in to access workspace databases.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}
	return true;
}

/**
 * Return allowed filter operators keyed by field type.
 *
 * @return array<string, string[]>
 */
function wp_mem_databases_operators_by_type(): array {
	return array(
		'text'     => array( 'eq', 'neq', 'contains', 'not_contains', 'is_empty', 'is_not_empty' ),
		'boolean'  => array( 'eq', 'neq', 'is_empty', 'is_not_empty' ),
		'number'   => array( 'eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'is_empty', 'is_not_empty' ),
		'date'     => array( 'on', 'before', 'after', 'on_or_before', 'on_or_after', 'is_empty', 'is_not_empty' ),
		'person'   => array( 'eq', 'neq', 'is_me', 'is_not_me', 'is_empty', 'is_not_empty' ),
		'status'   => array( 'eq', 'neq', 'in', 'not_in', 'is_empty', 'is_not_empty' ),
		'tags'     => array( 'contains', 'not_contains', 'is_empty', 'is_not_empty' ),
		'relation' => array( 'contains', 'not_contains', 'is_empty', 'is_not_empty' ),
	);
}

/**
 * Return allowed field types.
 *
 * @return string[]
 */
function wp_mem_databases_allowed_field_types(): array {
	return array( 'text', 'number', 'date', 'boolean', 'person', 'status', 'tags', 'relation' );
}

/**
 * Return default schema for a newly created database.
 *
 * @return array<int, array<string, mixed>>
 */
function wp_mem_databases_default_schema(): array {
	return array(
		array(
			'id'      => 'status',
			'name'    => __( 'Status', 'wp-mem' ),
			'type'    => 'status',
			'options' => array( 'To do', 'In progress', 'Review', 'Done' ),
			'default' => 'To do',
		),
		array(
			'id'      => 'due_date',
			'name'    => __( 'Due date', 'wp-mem' ),
			'type'    => 'date',
			'options' => array(),
			'default' => '',
		),
		array(
			'id'      => 'owner',
			'name'    => __( 'Owner', 'wp-mem' ),
			'type'    => 'person',
			'options' => array(),
			'default' => null,
		),
		array(
			'id'      => 'priority',
			'name'    => __( 'Priority', 'wp-mem' ),
			'type'    => 'number',
			'options' => array(),
			'default' => null,
		),
		array(
			'id'      => 'tags',
			'name'    => __( 'Tags', 'wp-mem' ),
			'type'    => 'tags',
			'options' => array( 'Design', 'Engineering', 'Docs', 'Urgent' ),
			'default' => array(),
		),
		array(
			'id'      => 'notes',
			'name'    => __( 'Notes', 'wp-mem' ),
			'type'    => 'text',
			'options' => array(),
			'default' => '',
		),
	);
}

/**
 * Build default saved views for a newly created database.
 *
 * @param array<int, array<string, mixed>> $schema   Database schema.
 * @param int                              $owner_id Creator user ID.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_databases_default_views( array $schema, int $owner_id ): array {
	$visible = array();
	$has_status = false;
	$has_date   = false;
	$status_id  = '';
	$date_id    = '';

	foreach ( $schema as $field ) {
		$visible[] = $field['id'];
		if ( 'status' === $field['type'] && '' === $status_id ) {
			$has_status = true;
			$status_id  = $field['id'];
		}
		if ( 'date' === $field['type'] && '' === $date_id ) {
			$has_date = true;
			$date_id  = $field['id'];
		}
	}

	$views = array(
		array(
			'id'            => 'view_table',
			'name'          => __( 'Table', 'wp-mem' ),
			'layout'        => 'table',
			'visibility'    => 'shared',
			'ownerId'       => (int) $owner_id,
			'groupBy'       => '',
			'statusField'   => $status_id,
			'dateField'     => $date_id,
			'sort'          => array(),
			'filters'       => array(),
			'visibleFields' => $visible,
			'pageSize'      => 25,
		),
		array(
			'id'            => 'view_list',
			'name'          => __( 'List', 'wp-mem' ),
			'layout'        => 'list',
			'visibility'    => 'shared',
			'ownerId'       => (int) $owner_id,
			'groupBy'       => '',
			'statusField'   => $status_id,
			'dateField'     => $date_id,
			'sort'          => array(),
			'filters'       => array(),
			'visibleFields' => array_slice( $visible, 0, 3 ),
			'pageSize'      => 25,
		),
	);

	$views[] = array_merge( $views[1], array( 'id' => 'view_gallery', 'name' => __( 'Gallery', 'wp-mem' ), 'layout' => 'grid' ) );

	if ( $has_status ) {
		$views[] = array(
			'id'            => 'view_board',
			'name'          => __( 'Board', 'wp-mem' ),
			'layout'        => 'board',
			'visibility'    => 'shared',
			'ownerId'       => (int) $owner_id,
			'groupBy'       => $status_id,
			'statusField'   => $status_id,
			'dateField'     => $date_id,
			'sort'          => array(),
			'filters'       => array(),
			'visibleFields' => array_slice( $visible, 0, 4 ),
			'pageSize'      => 25,
		);
	}

	if ( $has_date ) {
		$views[] = array(
			'id'            => 'view_calendar',
			'name'          => __( 'Calendar', 'wp-mem' ),
			'layout'        => 'calendar',
			'visibility'    => 'shared',
			'ownerId'       => (int) $owner_id,
			'groupBy'       => '',
			'statusField'   => $status_id,
			'dateField'     => $date_id,
			'sort'          => array(
				array(
					'field'     => $date_id,
					'direction' => 'asc',
				),
			),
			'filters'       => array(),
			'visibleFields' => array_slice( $visible, 0, 3 ),
			'pageSize'      => 100,
		);
	}

	return $views;
}

/**
 * Default quick filter presets for a new database.
 *
 * @param array<int, array<string, mixed>> $schema   Database schema.
 * @param int                              $owner_id Creator user ID.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_databases_default_presets( array $schema, int $owner_id = 0 ): array {
	$by_id   = wp_mem_databases_schema_map( $schema );
	$presets = array();

	if ( isset( $by_id['owner'], $by_id['status'] ) ) {
		$presets[] = array(
			'id'         => 'preset_my_open',
			'name'       => __( 'My open items', 'wp-mem' ),
			'visibility' => 'shared',
			'ownerId'    => max( 0, (int) $owner_id ),
			'filters'    => array(
				array(
					'field' => 'owner',
					'op'    => 'is_me',
					'value' => '',
				),
				array(
					'field' => 'status',
					'op'    => 'neq',
					'value' => 'Done',
				),
			),
		);
	}

	return $presets;
}


function wp_mem_databases_sanitize_id( string $raw ): string {
	$id = strtolower( trim( (string) $raw ) );
	$id = preg_replace( '/[^a-z0-9_-]+/', '_', $id );
	$id = trim( (string) $id, '_' );
	return substr( (string) $id, 0, 64 );
}

/**
 * Check whether a saved view identifier is safe for workspace URL routes and REST paths.
 *
 * @param mixed $view_id Raw view identifier.
 */
function wp_mem_databases_is_safe_view_id( mixed $view_id ): bool {
	return is_string( $view_id ) && 1 === preg_match( wp_mem_shared_route_regex( 'savedView' ), $view_id );
}

/**
 * Build a direct wp-mem workspace link for a database or one of its saved views (#42).
 *
 * @param int    $db_id   Database post ID.
 * @param string $view_id Optional saved view identifier.
 */
function wp_mem_databases_view_link( int $db_id, string $view_id = '' ): string {
	$base = wp_mem_entry_workspace_url() . '#/database/' . (int) $db_id;
	return wp_mem_databases_is_safe_view_id( $view_id ) ? $base . '/' . $view_id : $base;
}

/**
 * Normalize stored filter rules against the current schema (prune stale fields
 * and normalize boolean operands stored by earlier releases).
 *
 * @param array<int, mixed>                $filters Stored filter rules.
 * @param array<int, array<string, mixed>> $schema  Database schema.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_databases_normalize_filter_rules( mixed $filters, array $schema ): array {
	if ( ! is_array( $filters ) ) {
		return array();
	}
	$map   = wp_mem_databases_schema_map( $schema );
	$unary = array( 'is_empty', 'is_not_empty', 'is_me', 'is_not_me' );
	$clean = array();
	foreach ( $filters as $rule ) {
		if ( ! is_array( $rule ) ) {
			continue;
		}
		$field_id = (string) ( $rule['field'] ?? '' );
		$op       = (string) ( $rule['op'] ?? '' );
		if ( '' === $field_id || ! isset( $map[ $field_id ] ) ) {
			continue;
		}
		$type  = (string) ( $map[ $field_id ]['type'] ?? 'text' );
		$value = $rule['value'] ?? '';
		if ( in_array( $op, $unary, true ) ) {
			$value = '';
		} elseif ( 'boolean' === $type ) {
			$checked = wp_mem_databases_validate_field_value( $map[ $field_id ], $value );
			$value   = $checked['ok'] && is_bool( $checked['value'] ) ? $checked['value'] : false;
		} elseif ( in_array( $op, array( 'in', 'not_in' ), true ) ) {
			$list  = is_array( $value ) ? $value : array_map( 'trim', explode( ',', (string) $value ) );
			$value = array_values( array_filter( array_map( 'strval', $list ), static fn( $item ) => '' !== $item ) );
		} elseif ( is_bool( $value ) ) {
			$value = $value ? 'true' : 'false';
		} elseif ( ! is_array( $value ) ) {
			$value = (string) $value;
		}
		$clean[] = array(
			'field' => $field_id,
			'op'    => $op,
			'value' => $value,
		);
	}
	return $clean;
}

/**
 * Attach derived presentation fields (effectiveLayout and workspace link) to a saved view.
 *
 * @param array<string, mixed>             $view   Saved view array.
 * @param int                              $db_id  Database post ID.
 * @param array<int, array<string, mixed>> $schema Database schema.
 * @return array<string, mixed>
 */
function wp_mem_databases_format_view( array $view, int $db_id, array $schema ): array {
	$view['filters']         = wp_mem_databases_normalize_filter_rules( $view['filters'] ?? array(), $schema );
	$view['effectiveLayout'] = wp_mem_databases_resolve_layout( $view['layout'] ?? 'table', $schema );
	$view['link']            = wp_mem_databases_view_link( (int) $db_id, (string) ( $view['id'] ?? '' ) );
	return $view;
}

/**
 * Format a list of visible saved views with derived layout and workspace links.
 *
 * @param array<int, array<string, mixed>> $views  Saved views.
 * @param int                              $db_id  Database post ID.
 * @param array<int, array<string, mixed>> $schema Database schema.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_databases_format_views( array $views, int $db_id, array $schema ): array {
	return array_map(
		static fn( $view ) => wp_mem_databases_format_view( $view, $db_id, $schema ),
		$views
	);
}

/**
 * Load a database's schema array.
 *
 * @param int $db_id Database post ID.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_databases_get_schema( int $db_id ): array {
	$schema = get_post_meta( (int) $db_id, '_wp_mem_db_schema', true );
	if ( ! is_array( $schema ) ) {
		return wp_mem_databases_default_schema();
	}
	return array_values( $schema );
}

/**
 * Index a schema array by field ID.
 *
 * @param array<int, array<string, mixed>> $schema Schema list.
 * @return array<string, array<string, mixed>>
 */
function wp_mem_databases_schema_map( array $schema ): array {
	$map = array();
	foreach ( $schema as $field ) {
		if ( is_array( $field ) && ! empty( $field['id'] ) ) {
			$map[ $field['id'] ] = $field;
		}
	}
	return $map;
}

/**
 * Validate and normalize a schema array.
 *
 * @param array<int, mixed> $raw_fields Raw fields input.
 * @return array<int, array<string, mixed>>|WP_Error
 */
function wp_mem_databases_validate_schema( mixed $raw_fields ): array|WP_Error {
	if ( ! is_array( $raw_fields ) ) {
		return new WP_Error( 'invalid_schema', __( 'Fields must be a list.', 'wp-mem' ), array( 'status' => 422 ) );
	}

	$allowed_types = wp_mem_databases_allowed_field_types();
	$seen          = array();
	$normalized    = array();

	foreach ( $raw_fields as $item ) {
		if ( ! is_array( $item ) ) {
			return new WP_Error( 'invalid_field', __( 'Each field definition must be an object.', 'wp-mem' ), array( 'status' => 422 ) );
		}

		$name = sanitize_text_field( (string) ( $item['name'] ?? '' ) );
		$id   = wp_mem_databases_sanitize_id( $item['id'] ?? $name );
		if ( '' === $id || '' === $name ) {
			return new WP_Error( 'invalid_field', __( 'Each field requires a valid name and identifier.', 'wp-mem' ), array( 'status' => 422 ) );
		}
		if ( isset( $seen[ $id ] ) ) {
			return new WP_Error( 'duplicate_field', sprintf( __( 'Duplicate field identifier: %s', 'wp-mem' ), $id ), array( 'status' => 422 ) );
		}
		$seen[ $id ] = true;

		$type = strtolower( sanitize_key( (string) ( $item['type'] ?? 'text' ) ) );
		if ( ! in_array( $type, $allowed_types, true ) ) {
			return new WP_Error( 'invalid_field_type', sprintf( __( 'Unsupported field type: %s', 'wp-mem' ), $type ), array( 'status' => 422 ) );
		}

		$options = array();
		if ( in_array( $type, array( 'status', 'tags' ), true ) && ! empty( $item['options'] ) && is_array( $item['options'] ) ) {
			foreach ( $item['options'] as $opt ) {
				$clean = sanitize_text_field( (string) $opt );
				if ( '' !== $clean && ! in_array( $clean, $options, true ) ) {
					$options[] = $clean;
				}
			}
		}

		$field = array(
			'id'      => $id,
			'name'    => $name,
			'type'    => $type,
			'options' => $options,
			'default' => $item['default'] ?? null,
		);

	if ( array_key_exists( 'required', $item ) && ! empty( $item['required'] ) ) {
		$field['required'] = true;
	}

	if ( 'relation' === $type ) {
			$target_db = (int) ( $item['targetDb'] ?? 0 );
			$target_post = $target_db > 0 ? get_post( $target_db ) : null;
			if ( ! ( $target_post instanceof WP_Post ) || 'wp_mem_db' !== $target_post->post_type || ! wp_mem_databases_can_read( $target_post ) ) {
				return new WP_Error(
					'invalid_relation_target',
					sprintf( __( 'Relation field "%s" requires an accessible target database.', 'wp-mem' ), $name ),
					array( 'status' => 422 )
				);
			}
			$field['targetDb'] = $target_db;
			if ( ! empty( $item['reciprocalFieldId'] ) ) {
				$field['reciprocalFieldId'] = wp_mem_databases_sanitize_id( (string) $item['reciprocalFieldId'] );
			}
			if ( ! empty( $item['reciprocalName'] ) ) {
				$field['reciprocalName'] = sanitize_text_field( (string) $item['reciprocalName'] );
			}
		}

		if ( null !== $field['default'] && '' !== $field['default'] ) {
			$checked = wp_mem_databases_validate_field_value( $field, $field['default'] );
			if ( ! $checked['ok'] ) {
				return new WP_Error( 'invalid_field_default', $checked['error'], array( 'status' => 422 ) );
			}
			$field['default'] = $checked['value'];
		}
		$normalized[] = $field;
	}

	return $normalized;
}

/**
 * Normalize a block layout override string to a supported layout key, or empty string when absent/unsupported (#43, #471).
 *
 * @param mixed $layout Raw layout override.
 * @return string '' | 'table' | 'list' | 'grid' | 'board' | 'calendar'
 */
function wp_mem_databases_normalize_embed_layout( mixed $layout ): string {
	return wp_mem_shared_normalize_layout( $layout );
}

/**
 * Normalize an embedded database block's perPage value within safe numeric bounds (1–100) (#43).
 *
 * @param mixed $raw     Raw perPage attribute.
 * @param int   $default Fallback page size when absent or non-numeric.
 */
function wp_mem_databases_normalize_embed_per_page( mixed $raw, int $default = 25 ): int {
	$fallback = max( 1, min( 100, (int) $default ) );
	if ( null === $raw || '' === $raw || is_bool( $raw ) || ! is_numeric( $raw ) ) {
		return $fallback;
	}
	$value = (float) $raw;
	if ( ! is_finite( $value ) ) {
		return $fallback;
	}
	return max( 1, min( 100, (int) $value ) );
}

/**
 * Normalize embedded wp-mem/database block attributes consistently across server rendering and MCP (#43, #44).
 *
 * @param array<string, mixed> $attributes Raw block attributes.
 * @return array{databaseId: int, viewId: string, layout: string, perPage: int}
 */
function wp_mem_databases_normalize_embed_attributes( mixed $attributes ): array {
	$attrs = is_array( $attributes ) ? $attributes : array();
	return array(
		'databaseId' => max( 0, (int) ( $attrs['databaseId'] ?? 0 ) ),
		'viewId'     => trim( sanitize_text_field( (string) ( $attrs['viewId'] ?? '' ) ) ),
		'layout'     => wp_mem_databases_normalize_embed_layout( $attrs['layout'] ?? '' ),
		'perPage'    => wp_mem_databases_normalize_embed_per_page( $attrs['perPage'] ?? null, 25 ),
	);
}

/**
 * Validate a requested saved view ID against a database's views and current user visibility (#44, #48).
 * Never falls back silently for unknown, deleted, invalid, or another user's private view IDs.
 *
 * @param int                              $db_id   Database post ID.
 * @param array<int, array<string, mixed>> $schema  Database schema.
 * @param string                           $view_id Requested view identifier (empty selects default).
 * @return array<string, mixed>|null|WP_Error Null when empty, matched view array when accessible, or WP_Error.
 */
function wp_mem_databases_resolve_requested_view( int $db_id, array $schema, string $view_id ): array|null|WP_Error {
	$view_id = trim( (string) $view_id );
	if ( '' === $view_id ) {
		return null;
	}
	if ( ! wp_mem_databases_is_safe_view_id( $view_id ) ) {
		return new WP_Error(
			'invalid_view_id',
			__( 'Invalid view identifier.', 'wp-mem' ),
			array( 'status' => 422 )
		);
	}
	$all_views = wp_mem_databases_get_all_views( (int) $db_id, $schema );
	foreach ( $all_views as $candidate ) {
		if ( (string) ( $candidate['id'] ?? '' ) === $view_id ) {
			if ( 'private' === (string) ( $candidate['visibility'] ?? 'shared' ) && (int) ( $candidate['ownerId'] ?? 0 ) !== get_current_user_id() ) {
				return new WP_Error(
					'wp_mem_view_forbidden',
					__( 'You do not have access to this private view.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}
			return $candidate;
		}
	}
	return new WP_Error(
		'wp_mem_view_not_found',
		__( 'View not found in this database.', 'wp-mem' ),
		array( 'status' => 404 )
	);
}

/**
 * Validate a requested quick filter preset ID against a database's presets and current user visibility (#51, #569).
 * Never falls back silently for unknown, deleted, invalid, or another user's private preset IDs.
 *
 * @param int                              $db_id     Database post ID.
 * @param array<int, array<string, mixed>> $schema    Database schema.
 * @param string                           $preset_id Requested preset identifier (empty means none).
 * @return array<string, mixed>|null|WP_Error Null when empty, formatted preset array when accessible, or WP_Error.
 */
function wp_mem_databases_resolve_requested_preset( int $db_id, array $schema, string $preset_id ): array|null|WP_Error {
	$preset_id = trim( (string) $preset_id );
	if ( '' === $preset_id ) {
		return null;
	}
	if ( ! wp_mem_databases_is_safe_view_id( $preset_id ) ) {
		return new WP_Error(
			'invalid_preset_id',
			__( 'Invalid preset identifier.', 'wp-mem' ),
			array( 'status' => 422 )
		);
	}
	foreach ( wp_mem_databases_get_all_presets( (int) $db_id ) as $preset ) {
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
 * Parse a REST or query boolean flag without treating string "false" or "0" as true.
 *
 * @param mixed $value Raw boolean value.
 */
function wp_mem_databases_parse_bool_flag( mixed $value ): bool {
	if ( function_exists( 'rest_sanitize_boolean' ) ) {
		return (bool) rest_sanitize_boolean( $value );
	}
	if ( is_string( $value ) ) {
		$lower = strtolower( trim( $value ) );
		if ( in_array( $lower, array( 'false', '0', '' ), true ) ) {
			return false;
		}
	}
	return (bool) $value;
}

/**
 * Resolve layout against schema types using the shared manifest rules.
 *
 * @param string                           $layout Requested layout.
 * @param array<int, array<string, mixed>> $schema Database schema.
 */
function wp_mem_databases_resolve_layout( mixed $layout, array $schema ): string {
	$types = array();
	foreach ( $schema as $field ) {
		if ( ! empty( $field['type'] ) ) {
			$types[] = (string) $field['type'];
		}
	}

	return wp_mem_shared_resolve_layout( (string) $layout, $types );
}

/**
 * Validate a strict YYYY-MM-DD calendar date.
 *
 * @param string $value Date string.
 */
function wp_mem_databases_is_valid_date( mixed $value ): bool {
	if ( ! is_string( $value ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $matches ) ) {
		return false;
	}
	return checkdate( (int) $matches[2], (int) $matches[3], (int) $matches[1] );
}

/**
 * Sanitize a plain-data text value for database records (titles and text properties)
 * without stripping literal angle-bracket text, entities, quotes, Unicode, or line breaks.
 *
 * Output surfaces escape plain data on render.
 *
 * @param mixed $value             Raw scalar value.
 * @param bool  $preserve_newlines Whether to preserve line breaks.
 */
function wp_mem_databases_sanitize_text_value( mixed $value, bool $preserve_newlines = true ): string {
	if ( ! is_scalar( $value ) ) {
		return '';
	}
	$text = str_replace( array( "\r\n", "\r" ), "\n", (string) $value );
	if ( function_exists( 'wp_check_invalid_utf8' ) ) {
		$text = wp_check_invalid_utf8( $text );
	}
	if ( ! $preserve_newlines ) {
		$text = preg_replace( '/\n+/', ' ', $text );
	}
	$text = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', (string) $text );
	return is_string( $text ) ? $text : '';
}

/**
 * Insert or update a non-public wp_mem_record post while preserving literal plain-data titles
 * (newlines, angle brackets, ampersands, quotes, backslashes, Unicode) regardless of unfiltered_html.
 *
 * Suspends only `title_save_pre` `wp_filter_kses` around the write and leaves `content_save_pre`
 * untouched. All display and export surfaces escape titles on output.
 *
 * @param array<string, mixed> $postarr Unslashed post array.
 * @param bool                 $update  Whether calling wp_update_post() (true) or wp_insert_post() (false).
 */
function wp_mem_databases_save_record_post( array $postarr, bool $update = false ): int|WP_Error {
	$had_title_kses = function_exists( 'has_filter' ) && false !== has_filter( 'title_save_pre', 'wp_filter_kses' );
	if ( $had_title_kses ) {
		remove_filter( 'title_save_pre', 'wp_filter_kses' );
	}
	try {
		$slashed = wp_slash( $postarr );
		return $update ? wp_update_post( $slashed, true ) : wp_insert_post( $slashed, true );
	} finally {
		if ( $had_title_kses ) {
			add_filter( 'title_save_pre', 'wp_filter_kses' );
		}
	}
}

/**
 * Resolve the schema field ID mapped to a database's primary title column, if any
 * (for CSV imports whose first column is typed as number, date, or boolean).
 *
 * @param int                              $db_id  Database ID.
 * @param array<int, array<string, mixed>> $schema Database schema.
 * @return string Schema field ID or empty string when title is stored only in post_title.
 */
function wp_mem_databases_resolve_title_field_id( int $db_id, array $schema ): string {
	$title_field_id = (string) get_post_meta( (int) $db_id, '_wp_mem_title_field_id', true );
	$schema_map     = wp_mem_databases_schema_map( $schema );
	if ( '' !== $title_field_id && isset( $schema_map[ $title_field_id ] ) ) {
		return $title_field_id;
	}
	$title_column = (string) get_post_meta( (int) $db_id, '_wp_mem_title_column', true );
	if ( '' !== $title_column && isset( $schema_map['csv_1'] ) && (string) ( $schema_map['csv_1']['name'] ?? '' ) === $title_column ) {
		return 'csv_1';
	}
	return '';
}

/**
 * Validate and normalize a single field value against its schema definition.
 *
 * @param array<string, mixed> $field Field definition.
 * @return array{ok: bool, value: mixed, error: string}
 */
function wp_mem_databases_validate_field_value( array $field, mixed $value ): array {
	$type = (string) ( $field['type'] ?? 'text' );

	$is_empty = ( null === $value || '' === $value || ( in_array( $type, array( 'tags', 'relation' ), true ) && is_array( $value ) && empty( $value ) ) );
	if ( $is_empty ) {
		if ( ! empty( $field['required'] ) ) {
			return array(
				'ok'    => false,
				'value' => null,
				'error' => sprintf(
					__( '%s is required and cannot be cleared.', 'wp-mem' ),
					(string) ( $field['name'] ?? $field['id'] ?? __( 'This field', 'wp-mem' ) )
				),
			);
		}
		if ( 'tags' === $type || 'relation' === $type ) {
			return array( 'ok' => true, 'value' => array(), 'error' => '' );
		}
		if ( 'boolean' === $type || 'number' === $type || 'person' === $type ) {
			return array( 'ok' => true, 'value' => null, 'error' => '' );
		}
		return array( 'ok' => true, 'value' => '', 'error' => '' );
	}

	switch ( $type ) {
		case 'boolean':
			if ( ! in_array( $value, array( true, false, 1, 0, 'true', 'false', '1', '0' ), true ) ) {
				return array( 'ok' => false, 'value' => null, 'error' => __( 'Choose true or false.', 'wp-mem' ) );
			}
			return array( 'ok' => true, 'value' => in_array( $value, array( true, 'true', 1, '1' ), true ), 'error' => '' );

		case 'text':
			if ( ! is_scalar( $value ) ) {
				return array( 'ok' => false, 'value' => null, 'error' => __( 'Expected text value.', 'wp-mem' ) );
			}
			return array( 'ok' => true, 'value' => wp_mem_databases_sanitize_text_value( $value, true ), 'error' => '' );

		case 'number':
			if ( is_bool( $value ) || ! is_numeric( $value ) || ! is_finite( (float) $value ) ) {
				return array( 'ok' => false, 'value' => null, 'error' => __( 'Enter a valid number.', 'wp-mem' ) );
			}
			$num = (float) $value;
			if ( floor( $num ) === $num ) {
				$num = (int) $num;
			}
			return array( 'ok' => true, 'value' => $num, 'error' => '' );

		case 'date':
			if ( ! is_string( $value ) || ! wp_mem_databases_is_valid_date( trim( $value ) ) ) {
				return array( 'ok' => false, 'value' => null, 'error' => __( 'Enter a valid calendar date (YYYY-MM-DD).', 'wp-mem' ) );
			}
			return array( 'ok' => true, 'value' => trim( $value ), 'error' => '' );

		case 'person':
			if ( is_array( $value ) && isset( $value['id'] ) ) {
				$value = $value['id'];
			}
			if ( ! is_numeric( $value ) || (int) $value < 0 ) {
				return array( 'ok' => false, 'value' => null, 'error' => __( 'Select a valid person.', 'wp-mem' ) );
			}
			$user_id = (int) $value;
			if ( 0 === $user_id ) {
				return array( 'ok' => true, 'value' => null, 'error' => '' );
			}
			if ( ! get_userdata( $user_id ) ) {
				return array( 'ok' => false, 'value' => null, 'error' => __( 'Unknown user selected.', 'wp-mem' ) );
			}
			return array( 'ok' => true, 'value' => $user_id, 'error' => '' );

		case 'status':
			if ( ! is_scalar( $value ) ) {
				return array( 'ok' => false, 'value' => null, 'error' => __( 'Select a valid status option.', 'wp-mem' ) );
			}
			$status  = sanitize_text_field( (string) $value );
			$options = is_array( $field['options'] ?? null ) ? $field['options'] : array();
			if ( ! empty( $options ) && ! in_array( $status, $options, true ) ) {
				return array(
					'ok'    => false,
					'value' => null,
					'error' => sprintf( __( 'Invalid status "%s".', 'wp-mem' ), $status ),
				);
			}
			return array( 'ok' => true, 'value' => $status, 'error' => '' );

		case 'tags':
			if ( is_string( $value ) ) {
				$value = array_filter( array_map( 'trim', explode( ',', $value ) ), 'strlen' );
			}
			if ( ! is_array( $value ) ) {
				return array( 'ok' => false, 'value' => null, 'error' => __( 'Tags must be a list.', 'wp-mem' ) );
			}
			$options = is_array( $field['options'] ?? null ) ? $field['options'] : array();
			$clean   = array();
			foreach ( $value as $tag ) {
				if ( ! is_scalar( $tag ) ) {
					return array( 'ok' => false, 'value' => null, 'error' => __( 'Each tag must be text.', 'wp-mem' ) );
				}
				$tag_str = sanitize_text_field( (string) $tag );
				if ( '' === $tag_str ) {
					continue;
				}
				if ( ! empty( $options ) && ! in_array( $tag_str, $options, true ) ) {
					return array(
						'ok'    => false,
						'value' => null,
						'error' => sprintf( __( 'Unlisted tag "%s".', 'wp-mem' ), $tag_str ),
					);
				}
				if ( ! in_array( $tag_str, $clean, true ) ) {
					$clean[] = $tag_str;
				}
			}
			return array( 'ok' => true, 'value' => $clean, 'error' => '' );

		case 'relation':
			if ( ! is_array( $value ) ) {
				return array( 'ok' => false, 'value' => null, 'error' => __( 'Relation must be a list of record IDs.', 'wp-mem' ) );
			}
			$target_db = (int) ( $field['targetDb'] ?? 0 );
			$ids       = array();
			foreach ( $value as $raw_id ) {
				if ( is_array( $raw_id ) && isset( $raw_id['id'] ) ) {
					$raw_id = $raw_id['id'];
				}
				$target_id = (int) $raw_id;
				if ( $target_id <= 0 ) {
					return array( 'ok' => false, 'value' => null, 'error' => __( 'Invalid related record ID.', 'wp-mem' ) );
				}
				$target_post = get_post( $target_id );
				if ( ! ( $target_post instanceof WP_Post ) || ! in_array( $target_post->post_type, array( 'page', 'wp_mem_record' ), true ) || ! wp_mem_permissions_can_read_document( $target_post, 0, WP_Mem_Document_Read_Policy::LoginEditOnlyPageOrRecord ) ) {
					return array( 'ok' => false, 'value' => null, 'error' => __( 'Target record is unavailable or inaccessible.', 'wp-mem' ) );
				}
				$actual_db = (int) get_post_meta( $target_id, '_wp_mem_db', true );
				if ( $target_db > 0 && $actual_db !== $target_db ) {
					return array( 'ok' => false, 'value' => null, 'error' => __( 'Target record belongs to a different database.', 'wp-mem' ) );
				}
				if ( ! in_array( $target_id, $ids, true ) ) {
					$ids[] = $target_id;
				}
			}
			return array( 'ok' => true, 'value' => $ids, 'error' => '' );

		default:
			return array( 'ok' => true, 'value' => sanitize_text_field( (string) $value ), 'error' => '' );
	}
}

/**
 * Validate a set of field changes against a database schema.
 *
 * @param array<string, mixed>             $incoming Incoming field values.
 * @param array<int, array<string, mixed>> $schema   Database schema.
 * @return array{ok: bool, values: array<string, mixed>, errors: array<string, string>}
 */
function wp_mem_databases_validate_fields_payload( mixed $incoming, array $schema ): array {
	$map    = wp_mem_databases_schema_map( $schema );
	$values = array();
	$errors = array();

	if ( ! is_array( $incoming ) ) {
		return array(
			'ok'     => false,
			'values' => array(),
			'errors' => array( '_fields' => __( 'Fields must be an associative map.', 'wp-mem' ) ),
		);
	}

	foreach ( $incoming as $field_id => $raw_val ) {
		if ( ! isset( $map[ $field_id ] ) ) {
			$errors[ (string) $field_id ] = sprintf( __( 'Unknown field "%s".', 'wp-mem' ), sanitize_text_field( (string) $field_id ) );
			continue;
		}
		$checked = wp_mem_databases_validate_field_value( $map[ $field_id ], $raw_val );
		if ( ! $checked['ok'] ) {
			$errors[ $field_id ] = $checked['error'];
		} else {
			$values[ $field_id ] = $checked['value'];
		}
	}

	return array(
		'ok'     => empty( $errors ),
		'values' => $values,
		'errors' => $errors,
	);
}

/**
 * Validate filter rules against a database schema.
 *
 * @param array<int, mixed>                $raw_filters Filters.
 * @param array<int, array<string, mixed>> $schema      Database schema.
 * @return array<int, array<string, mixed>>|WP_Error
 */
function wp_mem_databases_validate_filters( mixed $raw_filters, array $schema ): array|WP_Error {
	if ( ! is_array( $raw_filters ) ) {
		return array();
	}
	$map       = wp_mem_databases_schema_map( $schema );
	$operators = wp_mem_databases_operators_by_type();
	$clean     = array();

	foreach ( $raw_filters as $rule ) {
		if ( ! is_array( $rule ) ) {
			continue;
		}
		$field_id = (string) ( $rule['field'] ?? '' );
		$op       = strtolower( sanitize_key( (string) ( $rule['op'] ?? '' ) ) );
		if ( ! isset( $map[ $field_id ] ) ) {
			return new WP_Error(
				'invalid_filter_field',
				sprintf( __( 'Unknown filter field "%s".', 'wp-mem' ), sanitize_text_field( $field_id ) ),
				array( 'status' => 422 )
			);
		}
		$type    = (string) $map[ $field_id ]['type'];
		$allowed = $operators[ $type ] ?? array();
		if ( ! in_array( $op, $allowed, true ) ) {
			return new WP_Error(
				'invalid_filter_operator',
				sprintf( __( 'Operator "%1$s" is not valid for field "%2$s" (%3$s).', 'wp-mem' ), $op, $field_id, $type ),
				array( 'status' => 422 )
			);
		}

		$value    = $rule['value'] ?? '';
		$is_multi = in_array( $op, array( 'in', 'not_in' ), true );
		$is_unary = in_array( $op, array( 'is_empty', 'is_not_empty', 'is_me', 'is_not_me' ), true );
		if ( ! $is_unary && ( ( ! is_scalar( $value ) && ! $is_multi ) || ( is_array( $value ) && count( array_filter( $value, 'is_scalar' ) ) !== count( $value ) ) ) ) {
			return new WP_Error( 'invalid_filter_value', __( 'Invalid filter value.', 'wp-mem' ), array( 'status' => 422 ) );
		}

		if ( $is_unary ) {
			$normalized = '';
		} elseif ( $is_multi ) {
			$list = is_array( $value ) ? $value : array_map( 'trim', explode( ',', (string) $value ) );
			$list = array_values( array_filter( array_map( static fn( $item ) => sanitize_text_field( (string) $item ), $list ), static fn( $item ) => '' !== $item ) );
			if ( empty( $list ) ) {
				return new WP_Error( 'invalid_filter_value', __( 'Select at least one status option.', 'wp-mem' ), array( 'status' => 422 ) );
			}
			$normalized = $list;
		} elseif ( 'boolean' === $type ) {
			$lower = is_bool( $value ) ? ( $value ? 'true' : 'false' ) : strtolower( trim( (string) $value ) );
			if ( in_array( $lower, array( 'true', '1' ), true ) ) {
				$normalized = true;
			} elseif ( in_array( $lower, array( 'false', '0' ), true ) ) {
				$normalized = false;
			} else {
				return new WP_Error( 'invalid_filter_value', __( 'Boolean filter requires true or false.', 'wp-mem' ), array( 'status' => 422 ) );
			}
		} else {
			if ( is_bool( $value ) ) {
				$value = $value ? 'true' : 'false';
			}
			$str_val = sanitize_text_field( (string) $value );
			if ( 'date' === $type && '' !== $str_val && ! wp_mem_databases_is_valid_date( $str_val ) ) {
				return new WP_Error( 'invalid_filter_value', __( 'Date filter requires a valid YYYY-MM-DD date.', 'wp-mem' ), array( 'status' => 422 ) );
			}
			if ( 'number' === $type && '' !== $str_val && ! is_numeric( $str_val ) ) {
				return new WP_Error( 'invalid_filter_value', __( 'Number filter requires a numeric value.', 'wp-mem' ), array( 'status' => 422 ) );
			}
			if ( in_array( $type, array( 'person', 'relation' ), true ) ) {
				if ( ! ctype_digit( $str_val ) || (int) $str_val <= 0 ) {
					return new WP_Error(
						'invalid_filter_value',
						sprintf( __( '%s filter requires a positive numeric ID.', 'wp-mem' ), ucfirst( $type ) ),
						array( 'status' => 422 )
					);
				}
				$str_val = (string) (int) $str_val;
			}
			$normalized = $str_val;
		}

		$clean[] = array(
			'field' => $field_id,
			'op'    => $op,
			'value' => $normalized,
		);
	}

	return $clean;
}

/**
 * Validate sort rules against a database schema.
 *
 * @param array<int, mixed>                $raw_sort Sort rules.
 * @param array<int, array<string, mixed>> $schema   Database schema.
 * @return array<int, array<string, string>>|WP_Error
 */
function wp_mem_databases_validate_sort( mixed $raw_sort, array $schema ): array|WP_Error {
	if ( is_array( $raw_sort ) && count( $raw_sort ) > 12 ) {
		return new WP_Error( 'invalid_sort', __( 'Choose at most 12 sort fields.', 'wp-mem' ), array( 'status' => 422 ) );
	}
	if ( ! is_array( $raw_sort ) ) {
		return array();
	}
	$map   = wp_mem_databases_schema_map( $schema );
	$clean = array();

	foreach ( $raw_sort as $rule ) {
		if ( ! is_array( $rule ) ) {
			continue;
		}
		$field = (string) ( $rule['field'] ?? '' );
		if ( '' === $field ) {
			continue;
		}
		if ( ! in_array( $field, array( 'title', 'createdAt', 'modifiedAt', 'id' ), true ) && ! isset( $map[ $field ] ) ) {
			return new WP_Error(
				'invalid_sort_field',
				sprintf( __( 'Unknown sort field "%s".', 'wp-mem' ), sanitize_text_field( $field ) ),
				array( 'status' => 422 )
			);
		}
		$dir     = strtolower( (string) ( $rule['direction'] ?? 'asc' ) );
		$clean[] = array(
			'field'     => $field,
			'direction' => 'desc' === $dir ? 'desc' : 'asc',
		);
	}

	return $clean;
}

/**
 * Load all saved views for a database (unfiltered by visibility).
 *
 * @param int                              $db_id  Database ID.
 * @param array<int, array<string, mixed>> $schema Database schema.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_databases_get_all_views( int $db_id, array $schema ): array {
	$views = get_post_meta( (int) $db_id, '_wp_mem_db_views', true );
	if ( ! is_array( $views ) || empty( $views ) ) {
		$db_post = get_post( (int) $db_id );
		$owner   = $db_post instanceof WP_Post ? (int) $db_post->post_author : get_current_user_id();
		return wp_mem_databases_default_views( $schema, $owner );
	}
	return array_values( $views );
}

/**
 * Filter saved views to only those visible to the current user (#49).
 *
 * @param array<int, array<string, mixed>> $views All views.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_databases_visible_views_for_user( array $views ): array {
	$uid     = get_current_user_id();
	$visible = array();
	foreach ( $views as $view ) {
		$vis = (string) ( $view['visibility'] ?? 'shared' );
		if ( 'private' === $vis && (int) ( $view['ownerId'] ?? 0 ) !== $uid ) {
			continue;
		}
		$visible[] = $view;
	}
	return $visible;
}

function wp_mem_databases_shared_view_ids( array $views ): mixed {
	$shared = array_filter( $views, static fn( $view ) => 'private' !== ( $view['visibility'] ?? 'shared' ) );
	return array_column( $shared, 'id' );
}

/**
 * Build the WordPress option key used to serialize writes to a database metadata collection.
 *
 * @param int    $db_id      Database post ID.
 * @param string $collection Collection key ('views', 'presets', or 'templates').
 */
function wp_mem_databases_collection_lock_name( int $db_id, string $collection ): string {
	return 'wp_mem_db_' . $collection . '_lock_' . absint( $db_id );
}

/**
 * Build the HTTP 409 conflict error when another writer holds a collection lock.
 *
 * @param string $collection Collection key ('views', 'presets', or 'templates').
 */
function wp_mem_databases_collection_busy_error( string $collection ): WP_Error {
	if ( 'presets' === $collection ) {
		return new WP_Error(
			'wp_mem_preset_busy',
			__( 'Another quick filter change is saving for this database. Refresh and try again.', 'wp-mem' ),
			array( 'status' => 409 )
		);
	}
	if ( 'templates' === $collection ) {
		return new WP_Error(
			'wp_mem_template_busy',
			__( 'Another template change is saving for this database. Refresh and try again.', 'wp-mem' ),
			array( 'status' => 409 )
		);
	}
	return new WP_Error(
		'wp_mem_view_busy',
		__( 'Another view change is saving for this database. Refresh and try again.', 'wp-mem' ),
		array( 'status' => 409 )
	);
}

/**
 * Flush in-request post and post-meta object caches so locked writes read fresh storage.
 *
 * @param int $db_id Database post ID.
 */
function wp_mem_databases_refresh_post_cache( int $db_id ): void {
	$db_id = absint( $db_id );
	if ( $db_id <= 0 || ! function_exists( 'wp_cache_delete' ) ) {
		return;
	}
	wp_cache_delete( $db_id, 'post_meta' );
	wp_cache_delete( $db_id, 'posts' );
}

/**
 * Generate a collection item ID guaranteed not to collide with existing items in the collection.
 *
 * @param string                           $prefix ID prefix (e.g. 'view_', 'preset_', 'tpl_').
 * @param array<int, array<string, mixed>> $items  Current collection items.
 */
function wp_mem_databases_unique_collection_id( string $prefix, array $items ): string {
	$existing = array();
	foreach ( $items as $item ) {
		if ( isset( $item['id'] ) ) {
			$existing[ (string) $item['id'] ] = true;
		}
	}

	for ( $i = 0; $i < 16; $i++ ) {
		$candidate = $prefix . wp_generate_password( 8, false, false );
		if ( ! isset( $existing[ $candidate ] ) ) {
			return $candidate;
		}
	}

	return $prefix . bin2hex( random_bytes( 6 ) );
}

/**
 * Serialize read-modify-write mutations to a database's views, presets or templates.
 *
 * Acquires the canonical per-database, per-collection lease lock via includes/locks.php,
 * retries briefly so overlapping writes serialize cleanly without dropping changes,
 * invalidates post/post_meta caches inside the critical section, and renews lock
 * ownership immediately before persisting metadata. Returns HTTP 409 when another
 * writer holds the lock beyond the retry window, when lock storage is unavailable,
 * or when a lease is superseded before commit.
 *
 * @param int      $db_id      Database post ID.
 * @param string   $collection Collection key ('views', 'presets', or 'templates').
 * @param callable $callback   Mutation callback receiving a $verify_lock closure.
 */
function wp_mem_databases_with_collection_lock( int $db_id, string $collection, callable $callback ): mixed {
	$db_id = absint( $db_id );
	$lock  = wp_mem_databases_collection_lock_name( $db_id, $collection );

	$max_attempts = 16;
	if ( function_exists( 'apply_filters' ) ) {
		$max_attempts = (int) apply_filters( 'wp_mem_databases_lock_max_attempts', $max_attempts, $db_id, $collection );
	}
	$max_attempts = max( 1, min( 50, $max_attempts ) );

	$delay_us = 20000;
	if ( function_exists( 'apply_filters' ) ) {
		$delay_us = (int) apply_filters( 'wp_mem_databases_lock_retry_delay_us', $delay_us, $db_id, $collection );
	}
	$delay_us = max( 0, min( 100000, $delay_us ) );

	$handle = false;
	for ( $attempt = 1; $attempt <= $max_attempts; $attempt++ ) {
		$handle = wp_mem_lock_acquire( $lock, array( 'ttl' => 60 ) );
		if ( false !== $handle ) {
			break;
		}
		if ( $attempt < $max_attempts ) {
			if ( function_exists( 'do_action' ) ) {
				do_action( 'wp_mem_databases_lock_retry', $db_id, $collection, $attempt );
			}
			if ( $delay_us > 0 ) {
				usleep( $delay_us );
			}
		}
	}

	if ( false === $handle ) {
		return wp_mem_databases_collection_busy_error( $collection );
	}

	try {
		wp_mem_databases_refresh_post_cache( $db_id );
		$verify_lock = static function () use ( &$handle, $collection ): mixed {
			$renewed = wp_mem_lock_renew( $handle );
			if ( false === $renewed ) {
				return wp_mem_databases_collection_busy_error( $collection );
			}
			$handle = $renewed;
			return true;
		};
		return $callback( $verify_lock );
	} finally {
		wp_mem_lock_release( $handle );
	}
}

/**
 * Enforce view update/delete permissions for the current user.
 *
 * @param WP_Post                  $db       Database post.
 * @param array<string, mixed>     $existing Existing view record.
 * @param array<string, mixed>|null $params   Optional update params (for visibility transitions).
 * @param string                   $action   'update' or 'delete'.
 * @return true|WP_Error
 */
function wp_mem_databases_can_mutate_view( WP_Post $db, array $existing, mixed $params = null, string $action = 'update' ): bool|WP_Error {
	$is_priv = 'private' === (string) ( $existing['visibility'] ?? 'shared' );
	$uid     = get_current_user_id();

	if ( $is_priv ) {
		if ( (int) ( $existing['ownerId'] ?? 0 ) !== $uid ) {
			$msg = 'delete' === $action
				? __( 'You do not have permission to delete this private view.', 'wp-mem' )
				: __( 'You do not have access to this private view.', 'wp-mem' );
			return new WP_Error( 'wp_mem_view_forbidden', $msg, array( 'status' => 403 ) );
		}
	} elseif ( ! wp_mem_databases_can_edit_post( $db ) ) {
		$msg = 'delete' === $action
			? __( 'You do not have permission to delete this shared view.', 'wp-mem' )
			: __( 'You do not have permission to modify this shared view.', 'wp-mem' );
		return new WP_Error( 'wp_mem_view_forbidden', $msg, array( 'status' => 403 ) );
	}

	if ( is_array( $params ) && array_key_exists( 'visibility', $params ) ) {
		$next_vis = 'private' === (string) $params['visibility'] ? 'private' : 'shared';
		if ( $is_priv && 'shared' === $next_vis && ! wp_mem_databases_can_edit_post( $db ) ) {
			return new WP_Error( 'wp_mem_view_forbidden', __( 'Only a database editor can share a view.', 'wp-mem' ), array( 'status' => 403 ) );
		}
		if ( ! $is_priv && 'private' === $next_vis && (int) ( $existing['ownerId'] ?? 0 ) !== $uid ) {
			return new WP_Error( 'wp_mem_view_forbidden', __( 'Only the owner can make this view private.', 'wp-mem' ), array( 'status' => 403 ) );
		}
	}

	return true;
}

/**
 * Enforce preset update/delete permissions for the current user.
 *
 * @param WP_Post                   $db       Database post.
 * @param array<string, mixed>      $existing Existing preset record.
 * @param array<string, mixed>|null $params   Optional update params (for visibility transitions).
 * @param string                    $action   'update' or 'delete'.
 * @return true|WP_Error
 */
function wp_mem_databases_can_mutate_preset( WP_Post $db, array $existing, mixed $params = null, string $action = 'update' ): bool|WP_Error {
	$is_priv  = 'private' === (string) ( $existing['visibility'] ?? 'shared' );
	$owner_id = (int) ( $existing['ownerId'] ?? 0 );
	$uid      = get_current_user_id();

	if ( $is_priv ) {
		if ( $owner_id !== $uid ) {
			$msg = 'delete' === $action
				? __( 'You do not have permission to delete this private preset.', 'wp-mem' )
				: __( 'You do not have access to this private preset.', 'wp-mem' );
			return new WP_Error( 'wp_mem_preset_forbidden', $msg, array( 'status' => 403 ) );
		}
	} elseif ( ! wp_mem_databases_can_edit_post( $db ) ) {
		$msg = 'delete' === $action
			? __( 'You do not have permission to delete this shared preset.', 'wp-mem' )
			: __( 'You do not have permission to modify this shared preset.', 'wp-mem' );
		return new WP_Error( 'wp_mem_preset_forbidden', $msg, array( 'status' => 403 ) );
	}

	if ( is_array( $params ) && array_key_exists( 'visibility', $params ) ) {
		$vis = (string) $params['visibility'];
		if ( $is_priv && 'shared' === $vis && ! wp_mem_databases_can_edit_post( $db ) ) {
			return new WP_Error( 'wp_mem_preset_forbidden', __( 'Only a database editor can share a preset.', 'wp-mem' ), array( 'status' => 403 ) );
		}
		if ( ! $is_priv && 'private' === $vis && ( $owner_id <= 0 || $owner_id !== $uid ) ) {
			return new WP_Error( 'wp_mem_preset_forbidden', __( 'Only the owner can make this preset private.', 'wp-mem' ), array( 'status' => 403 ) );
		}
	}

	return true;
}

function wp_mem_databases_save_views( int $db_id, array $views ): mixed {
	$shared = wp_mem_databases_shared_view_ids( $views );
	if ( ! $shared ) {
		return new WP_Error( 'wp_mem_last_view', __( 'A database must retain at least one shared view.', 'wp-mem' ), array( 'status' => 422 ) );
	}
	update_post_meta( $db_id, '_wp_mem_db_views', $views );
	if ( ! in_array( get_post_meta( $db_id, '_wp_mem_db_default_view', true ), $shared, true ) ) {
		update_post_meta( $db_id, '_wp_mem_db_default_view', $shared[0] );
	}
	return true;
}

/**
 * Load all saved quick filter presets for a database (unfiltered by visibility).
 *
 * @param int $db_id Database ID.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_databases_get_all_presets( int $db_id ): array {
	$presets = get_post_meta( (int) $db_id, '_wp_mem_db_presets', true );
	return is_array( $presets ) ? array_values( $presets ) : array();
}

/**
 * Filter presets to only those visible to the current user (#51).
 *
 * @param array<int, array<string, mixed>> $presets All presets.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_databases_visible_presets_for_user( array $presets ): array {
	$uid     = get_current_user_id();
	$visible = array();
	foreach ( $presets as $preset ) {
		if ( ! is_array( $preset ) ) {
			continue;
		}
		$vis = (string) ( $preset['visibility'] ?? 'shared' );
		if ( 'private' === $vis && (int) ( $preset['ownerId'] ?? 0 ) !== $uid ) {
			continue;
		}
		$visible[] = $preset;
	}
	return $visible;
}

/**
 * Normalize a saved preset for REST/MCP responses (#51).
 *
 * @param array<string, mixed>             $preset Raw preset array.
 * @param array<int, array<string, mixed>> $schema Database schema.
 * @return array<string, mixed>
 */
function wp_mem_databases_format_preset( array $preset, array $schema ): array {
	return array(
		'id'         => (string) ( $preset['id'] ?? '' ),
		'name'       => (string) ( $preset['name'] ?? '' ),
		'visibility' => 'private' === (string) ( $preset['visibility'] ?? 'shared' ) ? 'private' : 'shared',
		'ownerId'    => max( 0, (int) ( $preset['ownerId'] ?? 0 ) ),
		'filters'    => wp_mem_databases_normalize_filter_rules( $preset['filters'] ?? array(), $schema ),
	);
}

/**
 * Check whether a target post ID is a readable record in the expected target database.
 *
 * @param int $target_id Candidate target record ID.
 * @param int $target_db Expected target database ID (0 to allow any valid database record).
 */
function wp_mem_databases_is_readable_relation_target( int $target_id, int $target_db = 0 ): bool {
	$tid   = (int) $target_id;
	$tpost = $tid > 0 ? get_post( $tid ) : null;
	if ( ! ( $tpost instanceof WP_Post ) || ! in_array( $tpost->post_type, array( 'page', 'wp_mem_record' ), true ) ) {
		return false;
	}
	if ( $target_db > 0 && (int) get_post_meta( $tid, '_wp_mem_db', true ) !== (int) $target_db ) {
		return false;
	}
	return wp_mem_permissions_can_read_document( $tpost, 0, WP_Mem_Document_Read_Policy::LoginEditOnlyPageOrRecord );
}

/**
 * Filter a list of relation target IDs to those readable by the current user.
 *
 * @param mixed $raw_ids   Raw relation ID list.
 * @param int   $target_db Target database ID.
 * @return int[]
 */
function wp_mem_databases_filter_readable_relation_ids( mixed $raw_ids, int $target_db = 0 ): array {
	if ( ! is_array( $raw_ids ) ) {
		return array();
	}
	$ids   = array_values( array_unique( array_filter( array_map( 'intval', $raw_ids ) ) ) );
	$clean = array();
	foreach ( $ids as $tid ) {
		if ( wp_mem_databases_is_readable_relation_target( $tid, (int) $target_db ) ) {
			$clean[] = $tid;
		}
	}
	return $clean;
}

/**
 * Merge a caller's submitted relation target IDs against their readable subset,
 * preserving untouched existing links outside the caller's read scope (#54).
 *
 * @param mixed $existing_ids  Existing stored target record IDs.
 * @param mixed $submitted_ids Validated target record IDs submitted by the current editor.
 * @param int   $target_db     Target database ID.
 * @return int[]
 */
function wp_mem_databases_merge_relation_ids( mixed $existing_ids, mixed $submitted_ids, int $target_db = 0 ): array {
	$existing  = is_array( $existing_ids ) ? array_values( array_unique( array_filter( array_map( 'intval', $existing_ids ) ) ) ) : array();
	$submitted = is_array( $submitted_ids ) ? array_values( array_unique( array_filter( array_map( 'intval', $submitted_ids ) ) ) ) : array();
	$preserved = array();

	foreach ( $existing as $tid ) {
		if ( in_array( $tid, $submitted, true ) ) {
			continue;
		}
		$tpost = get_post( $tid );
		if ( ! ( $tpost instanceof WP_Post )
			|| ! in_array( $tpost->post_type, array( 'page', 'wp_mem_record' ), true )
			|| in_array( $tpost->post_status, array( 'auto-draft', 'inherit' ), true ) ) {
			continue;
		}
		if ( $target_db > 0 && (int) get_post_meta( $tid, '_wp_mem_db', true ) !== (int) $target_db ) {
			continue;
		}
		if ( ! wp_mem_permissions_can_read_document( $tpost, 0, WP_Mem_Document_Read_Policy::LoginEditOnlyPageOrRecord ) ) {
			$preserved[] = $tid;
		}
	}

	return array_values( array_unique( array_merge( $submitted, $preserved ) ) );
}

/**
 * Reconcile template default field values against the current database schema (#56).
 *
 * Drops fields removed from the schema or values incompatible with current types/options.
 * When $filter_access is true, also enforces object-level read access on relation defaults.
 * When $filter_access is false (e.g., schema reconciliation on disk), preserves valid
 * stored relation targets even if the current editor cannot read them.
 *
 * @param mixed                            $raw_fields    Stored template defaults map.
 * @param array<int, array<string, mixed>> $schema        Current database schema.
 * @param bool                             $filter_access Whether to filter relation targets for the current reader.
 * @return array<string, mixed>
 */
function wp_mem_databases_reconcile_template_fields( mixed $raw_fields, array $schema, bool $filter_access = true ): array {
	if ( ! is_array( $raw_fields ) ) {
		return array();
	}
	$schema_map = wp_mem_databases_schema_map( $schema );
	$reconciled = array();

	foreach ( $raw_fields as $field_id => $raw_val ) {
		if ( ! isset( $schema_map[ $field_id ] ) ) {
			continue;
		}
		$def  = $schema_map[ $field_id ];
		$type = (string) ( $def['type'] ?? 'text' );

		if ( 'relation' === $type ) {
			if ( ! is_array( $raw_val ) ) {
				continue;
			}
			$target_db = (int) ( $def['targetDb'] ?? 0 );
			if ( $filter_access ) {
				$reconciled[ $field_id ] = wp_mem_databases_filter_readable_relation_ids( $raw_val, $target_db );
			} else {
				$ids  = array_values( array_unique( array_filter( array_map( 'intval', $raw_val ) ) ) );
				$kept = array();
				foreach ( $ids as $tid ) {
					$tpost = get_post( $tid );
					if ( ! ( $tpost instanceof WP_Post )
						|| ! in_array( $tpost->post_type, array( 'page', 'wp_mem_record' ), true )
						|| in_array( $tpost->post_status, array( 'auto-draft', 'inherit' ), true ) ) {
						continue;
					}
					if ( $target_db > 0 && (int) get_post_meta( $tid, '_wp_mem_db', true ) !== $target_db ) {
						continue;
					}
					$kept[] = $tid;
				}
				$reconciled[ $field_id ] = $kept;
			}
			continue;
		}

		if ( 'tags' === $type ) {
			if ( is_string( $raw_val ) ) {
				$raw_tags = array_filter( array_map( 'trim', explode( ',', $raw_val ) ), 'strlen' );
			} elseif ( is_array( $raw_val ) ) {
				$raw_tags = $raw_val;
			} else {
				continue;
			}
			$options = is_array( $def['options'] ?? null ) ? $def['options'] : array();
			$clean   = array();
			foreach ( $raw_tags as $tag ) {
				if ( ! is_scalar( $tag ) ) {
					continue;
				}
				$tag_str = sanitize_text_field( (string) $tag );
				if ( '' === $tag_str ) {
					continue;
				}
				if ( ! empty( $options ) && ! in_array( $tag_str, $options, true ) ) {
					continue;
				}
				if ( ! in_array( $tag_str, $clean, true ) ) {
					$clean[] = $tag_str;
				}
			}
			$reconciled[ $field_id ] = $clean;
			continue;
		}

		$checked = wp_mem_databases_validate_field_value( $def, $raw_val );
		if ( $checked['ok'] ) {
			$reconciled[ $field_id ] = $checked['value'];
		}
	}

	return $reconciled;
}

/**
 * Format a single entry template for responses using schema reconciliation and object-level access filtering (#56).
 *
 * @param array<string, mixed>             $tpl    Raw template array.
 * @param int                              $db_id  Database ID.
 * @param array<int, array<string, mixed>> $schema Current database schema.
 * @return array<string, mixed>
 */
function wp_mem_databases_format_template( array $tpl, int $db_id, array $schema ): array {
	return array(
		'id'          => (string) ( $tpl['id'] ?? '' ),
		'dbId'        => (int) ( $tpl['dbId'] ?? $db_id ),
		'name'        => (string) ( $tpl['name'] ?? '' ),
		'description' => (string) ( $tpl['description'] ?? '' ),
		'fields'      => wp_mem_databases_reconcile_template_fields( $tpl['fields'] ?? array(), $schema, true ),
		'content'     => (string) ( $tpl['content'] ?? '' ),
	);
}

/**
 * Load visible, normalized presets for a database (#51).
 *
 * @param int $db_id Database ID.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_databases_get_presets( int $db_id ): array {
	$schema  = wp_mem_databases_get_schema( (int) $db_id );
	$visible = wp_mem_databases_visible_presets_for_user( wp_mem_databases_get_all_presets( $db_id ) );
	return array_map(
		static fn( $preset ) => wp_mem_databases_format_preset( $preset, $schema ),
		$visible
	);
}

/**
 * Format all entry templates on a database for responses (#56).
 *
 * @param int                              $db_id     Database ID.
 * @param array<int, array<string, mixed>> $templates Raw templates list.
 * @param array<int, array<string, mixed>> $schema    Current database schema.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_databases_format_templates( int $db_id, array $templates, array $schema ): array {
	$formatted = array();
	foreach ( $templates as $tpl ) {
		if ( is_array( $tpl ) ) {
			$formatted[] = wp_mem_databases_format_template( $tpl, (int) $db_id, $schema );
		}
	}
	return $formatted;
}

/**
 * Filter any restricted relation default IDs out of schema definitions before returning to a reader.
 *
 * @param array<int, array<string, mixed>> $schema Raw schema.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_databases_format_schema_for_reader( array $schema ): array {
	$formatted = array();
	foreach ( $schema as $field ) {
		if ( is_array( $field ) && 'relation' === ( $field['type'] ?? '' ) && is_array( $field['default'] ?? null ) ) {
			$field['default'] = wp_mem_databases_filter_readable_relation_ids(
				$field['default'],
				(int) ( $field['targetDb'] ?? 0 )
			);
		}
		$formatted[] = $field;
	}
	return $formatted;
}

/**
 * Parse a strictly positive integer concurrency token (schemaVersion or revision).
 *
 * Accepts positive integers and canonical positive digit strings (for form/query requests),
 * rejecting null, booleans, floats, arrays, zero, negative values, and non-numeric strings.
 *
 * @param mixed $raw Raw input value.
 * @return int|null Positive integer token, or null when missing/invalid.
 */
function wp_mem_databases_parse_version_token( mixed $raw ): ?int {
	if ( is_int( $raw ) ) {
		return $raw >= 1 ? $raw : null;
	}
	if ( is_string( $raw ) && 1 === preg_match( '/^[1-9]\d*$/D', $raw ) ) {
		$parsed = (int) $raw;
		return ( (string) $parsed === $raw && $parsed >= 1 ) ? $parsed : null;
	}
	return null;
}

/**
 * Require and validate a positive integer optimistic concurrency token at the REST boundary.
 *
 * @param array<string, mixed> $params          Request parameter array.
 * @param string               $key             Parameter name ('schemaVersion' or 'revision').
 * @param string               $missing_code    WP_Error code when omitted/null/empty.
 * @param string               $missing_message Error message when omitted/null/empty.
 * @param string               $invalid_code    WP_Error code when present but malformed.
 * @param string               $invalid_message Error message when present but malformed.
 * @return int|WP_Error Validated positive integer token or 422 WP_Error.
 */
function wp_mem_databases_require_version_token( array $params, string $key, string $missing_code, string $missing_message, string $invalid_code, string $invalid_message ): int|WP_Error {
	if ( ! array_key_exists( $key, $params ) || null === $params[ $key ] || '' === $params[ $key ] ) {
		return new WP_Error( $missing_code, $missing_message, array( 'status' => 422 ) );
	}
	$parsed = wp_mem_databases_parse_version_token( $params[ $key ] );
	if ( null === $parsed ) {
		return new WP_Error( $invalid_code, $invalid_message, array( 'status' => 422 ) );
	}
	return $parsed;
}

/**
 * Build the canonical option lock key for a database schema.
 *
 * @param int $db_id Database post ID.
 */
function wp_mem_databases_schema_lock_key( int $db_id ): string {
	return 'wp_mem_db_schema_lock_' . (int) $db_id;
}

/**
 * Lock one or more databases in ascending numeric ID order using the canonical lock layer.
 *
 * Deterministic ID ordering prevents AB/BA deadlocks when two databases add
 * reciprocal relations to each other simultaneously. Fails closed if any lock
 * cannot be acquired, releasing earlier holds in reverse order.
 *
 * @param int[] $db_ids Database post IDs to lock.
 * @param int   $ttl    Lease TTL in seconds.
 * @return array<int, array<string, mixed>>|false Acquired lock handles keyed by DB ID, or false if busy.
 */
function wp_mem_databases_lock_schemas( array $db_ids, int $ttl = 60 ): array|bool {
	if ( ! function_exists( 'wp_mem_lock_acquire' ) ) {
		return false;
	}
	$sorted = array_values( array_unique( array_filter( array_map( 'intval', $db_ids ), static fn( $id ) => $id > 0 ) ) );
	sort( $sorted, SORT_NUMERIC );
	if ( empty( $sorted ) ) {
		return array();
	}
	$acquired = array();

	foreach ( $sorted as $db_id ) {
		$handle = wp_mem_lock_acquire(
			wp_mem_databases_schema_lock_key( $db_id ),
			array( 'ttl' => max( 1, (int) $ttl ) )
		);
		if ( false === $handle ) {
			wp_mem_databases_unlock_schemas( $acquired );
			return false;
		}
		$acquired[ $db_id ] = $handle;
	}

	return $acquired;
}

/**
 * Confirm this request still owns every held database schema lock handle.
 *
 * @param array<int, array<string, mixed>> $locks Lock handles keyed by DB ID.
 */
function wp_mem_databases_owns_schema_locks( array $locks ): bool {
	if ( ! function_exists( 'wp_mem_lock_owns' ) ) {
		return false;
	}
	foreach ( $locks as $handle ) {
		if ( ! wp_mem_lock_owns( $handle ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Release previously acquired database schema lock handles in reverse order.
 *
 * @param array<int, array<string, mixed>> $locks Lock handles from wp_mem_databases_lock_schemas().
 */
function wp_mem_databases_unlock_schemas( array $locks ): void {
	if ( ! function_exists( 'wp_mem_lock_release' ) ) {
		return;
	}
	foreach ( array_reverse( $locks ) as $handle ) {
		wp_mem_lock_release( $handle );
	}
}

/**
 * Collect distinct target database IDs that will be mutated by reciprocal relation
 * fields, enforcing read/edit permissions before any target lock is acquired (#55).
 *
 * @param array<int, array<string, mixed>> $validated_schema Validated proposed source schema.
 * @param int                              $source_db_id     Source database ID, or 0 on creation.
 * @return int[]|WP_Error Sorted target database IDs needing locks, or permission/validation WP_Error.
 */
function wp_mem_databases_collect_reciprocal_lock_ids( array $validated_schema, int $source_db_id = 0 ): array|WP_Error {
	$target_ids   = array();
	$source_db_id = (int) $source_db_id;

	foreach ( $validated_schema as $field ) {
		if ( 'relation' !== ( $field['type'] ?? '' ) ) {
			continue;
		}
		$target_db = (int) ( $field['targetDb'] ?? 0 );
		if ( $target_db <= 0 || ( $source_db_id > 0 && $target_db === $source_db_id ) ) {
			continue;
		}

		$reciprocal_name = trim( (string) ( $field['reciprocalName'] ?? '' ) );
		$reciprocal_id   = wp_mem_databases_sanitize_id( (string) ( $field['reciprocalFieldId'] ?? '' ) );

		if ( '' === $reciprocal_name && '' === $reciprocal_id ) {
			continue;
		}

		$target_post = get_post( $target_db );
		if ( ! ( $target_post instanceof WP_Post ) || 'wp_mem_db' !== $target_post->post_type || ! wp_mem_databases_can_read( $target_post ) ) {
			return new WP_Error(
				'invalid_relation_target',
				sprintf( __( 'Relation field "%s" requires an accessible target database.', 'wp-mem' ), (string) ( $field['name'] ?? '' ) ),
				array( 'status' => 422 )
			);
		}

		$needs_target_write = ( '' !== $reciprocal_name && '' === $reciprocal_id );
		if ( ! $needs_target_write && '' !== $reciprocal_id ) {
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $target_db, 'post_meta' );
			}
			$target_map = wp_mem_databases_schema_map( wp_mem_databases_get_schema( $target_db ) );
			if ( isset( $target_map[ $reciprocal_id ] )
				&& 'relation' === ( $target_map[ $reciprocal_id ]['type'] ?? '' )
				&& '' === wp_mem_databases_sanitize_id( (string) ( $target_map[ $reciprocal_id ]['reciprocalFieldId'] ?? '' ) ) ) {
				$needs_target_write = true;
			}
		}

		if ( $needs_target_write ) {
			if ( ! wp_mem_databases_can_edit_post( $target_post ) ) {
				return new WP_Error(
					'wp_mem_reciprocal_forbidden',
					__( 'You need edit access to both databases to create a two-way relation.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}
			$target_ids[] = $target_db;
		}
	}

	$target_ids = array_values( array_unique( $target_ids ) );
	sort( $target_ids, SORT_NUMERIC );
	return $target_ids;
}

/**
 * Snapshot a target database's live schema and schemaVersion together.
 *
 * Reads schemaVersion before and after loading the schema so a concurrent write
 * during the snapshot is detected immediately rather than paired with stale fields.
 *
 * @param int $target_db Target database ID.
 * @return array{original: array<int, array<string, mixed>>, next: array<int, array<string, mixed>>, map: array<string, array<string, mixed>>, version: int}|WP_Error
 */
function wp_mem_databases_snapshot_target_schema( int $target_db ): array|WP_Error {
	$target_db = (int) $target_db;
	if ( function_exists( 'wp_cache_delete' ) ) {
		wp_cache_delete( $target_db, 'post_meta' );
	}
	$version_before = function_exists( 'wp_mem_schema_version_fresh' )
		? wp_mem_schema_version_fresh( $target_db )
		: wp_mem_schema_version( $target_db );
	$orig           = wp_mem_databases_get_schema( $target_db );
	$version_after  = function_exists( 'wp_mem_schema_version_fresh' )
		? wp_mem_schema_version_fresh( $target_db )
		: wp_mem_schema_version( $target_db );

	if ( $version_before !== $version_after ) {
		return new WP_Error(
			'stale_schema',
			__( 'A related target database schema changed while saving. Reload before saving.', 'wp-mem' ),
			array( 'status' => 409 )
		);
	}

	return array(
		'original' => $orig,
		'next'     => $orig,
		'map'      => wp_mem_databases_schema_map( $orig ),
		'version'  => $version_before,
	);
}

/**
 * Verify that every target database requiring a reciprocal schema write is held in $locks.
 *
 * Prevents committing a target that transitioned from paired to unpaired between
 * pre-lock discovery and planning without holding its schema lock.
 *
 * @param array<int, array<string, mixed>> $target_updates Planned target mutations.
 * @param array<int, array<string, mixed>> $locks          Currently held schema lock handles.
 */
function wp_mem_databases_target_updates_locked( array $target_updates, array $locks ): bool {
	foreach ( $target_updates as $target_db => $update ) {
		$target_db = (int) $target_db;
		if ( ( $update['next'] ?? null ) === ( $update['original'] ?? null ) ) {
			continue;
		}
		if ( ! isset( $locks[ $target_db ] ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Restore a database post's prior title and content after an aborted update.
 *
 * Uses WordPress core `wp_update_post()` with `wp_slash()` and temporarily
 * suspends kses and empty-content guards so the exact prior title and
 * description are restored without re-filtering or rejecting empty values.
 *
 * @param array{ID: int, post_title: string, post_content: string} $prior_state Prior raw post fields.
 * @return bool True when the prior state was restored cleanly.
 */
function wp_mem_databases_restore_post_fields( array $prior_state ): bool {
	$post_id = (int) $prior_state['ID'];
	if ( $post_id <= 0 ) {
		return false;
	}

	$payload = array(
		'ID'           => $post_id,
		'post_title'   => (string) $prior_state['post_title'],
		'post_content' => (string) $prior_state['post_content'],
	);

	$suspend_kses   = function_exists( 'kses_remove_filters' ) && function_exists( 'kses_init_filters' )
		&& ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'unfiltered_html' ) );
	$had_title_kses = ! $suspend_kses && function_exists( 'has_filter' ) && false !== has_filter( 'title_save_pre', 'wp_filter_kses' );
	$allow_empty    = static fn( mixed $maybe_empty ): bool => false;

	if ( $suspend_kses ) {
		kses_remove_filters();
	} elseif ( $had_title_kses ) {
		remove_filter( 'title_save_pre', 'wp_filter_kses' );
	}
	if ( function_exists( 'add_filter' ) ) {
		add_filter( 'wp_insert_post_empty_content', $allow_empty, PHP_INT_MAX );
	}

	try {
		$slashed = function_exists( 'wp_slash' ) ? wp_slash( $payload ) : $payload;
		$result  = wp_update_post( $slashed, true );
	} finally {
		if ( function_exists( 'remove_filter' ) ) {
			remove_filter( 'wp_insert_post_empty_content', $allow_empty, PHP_INT_MAX );
		}
		if ( $suspend_kses ) {
			kses_init_filters();
		} elseif ( $had_title_kses ) {
			add_filter( 'title_save_pre', 'wp_filter_kses' );
		}
	}

	if ( is_wp_error( $result ) ) {
		return false;
	}
	if ( function_exists( 'clean_post_cache' ) ) {
		clean_post_cache( $post_id );
	}
	return true;
}

/**
 * Roll back previously committed target database schema updates (#55).
 *
 * @param array<int, array<string, mixed>> $committed Commit entries returned by wp_mem_schema_commit().
 * @return bool True when every committed target rolled back cleanly.
 */
function wp_mem_databases_rollback_reciprocal_commits( array $committed ): bool {
	$all_ok = true;
	foreach ( array_reverse( $committed ) as $entry ) {
		if ( function_exists( 'wp_mem_schema_rollback_entry' ) ) {
			if ( ! wp_mem_schema_rollback_entry( $entry ) ) {
				$all_ok = false;
			}
		} elseif ( ! empty( $entry['db_id'] ) && array_key_exists( 'schema', $entry ) ) {
			if ( false === update_post_meta( (int) $entry['db_id'], '_wp_mem_db_schema', $entry['schema'] ) ) {
				$all_ok = false;
			}
		}
	}
	return $all_ok;
}

/**
 * Validate and plan two-way reciprocal relation schema changes across source and target databases (#55).
 *
 * Enforces edit capabilities on every target database whose schema must be modified BEFORE
 * mutating either database so unauthorized requests are rejected cleanly without silently
 * downgrading to a one-way relation, and captures each target database's schemaVersion for
 * compare-and-swap verification at commit time.
 *
 * @param array<int, array<string, mixed>> $validated_schema Validated proposed source schema.
 * @param int                              $source_db_id     Existing source database ID, or 0 on creation.
 * @return array{schema: array<int, array<string, mixed>>, target_updates: array<int, array<string, mixed>>}|WP_Error
 */
function wp_mem_databases_plan_reciprocal_schema( array $validated_schema, int $source_db_id = 0 ): array|WP_Error {
	$planned_schema = $validated_schema;
	$source_ids     = array_keys( wp_mem_databases_schema_map( $validated_schema ) );
	$target_updates = array();

	foreach ( $planned_schema as $idx => $field ) {
		if ( 'relation' !== ( $field['type'] ?? '' ) ) {
			continue;
		}

		$target_db   = (int) ( $field['targetDb'] ?? 0 );
		$target_post = $target_db > 0 ? get_post( $target_db ) : null;
		if ( ! ( $target_post instanceof WP_Post ) || 'wp_mem_db' !== $target_post->post_type || ! wp_mem_databases_can_read( $target_post ) ) {
			return new WP_Error(
				'invalid_relation_target',
				sprintf( __( 'Relation field "%s" requires an accessible target database.', 'wp-mem' ), (string) ( $field['name'] ?? '' ) ),
				array( 'status' => 422 )
			);
		}

		$reciprocal_name = trim( (string) ( $field['reciprocalName'] ?? '' ) );
		$reciprocal_id   = wp_mem_databases_sanitize_id( (string) ( $field['reciprocalFieldId'] ?? '' ) );

		if ( '' !== $reciprocal_name && '' === $reciprocal_id ) {
			if ( ! wp_mem_databases_can_edit_post( $target_post ) ) {
				return new WP_Error(
					'wp_mem_reciprocal_forbidden',
					__( 'You need edit access to both databases to create a two-way relation.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}

			// Self-relation reciprocal pairing on the same database.
			if ( $source_db_id > 0 && $target_db === $source_db_id ) {
				$taken = array_fill_keys( $source_ids, true );
				$rfid  = wp_mem_databases_sanitize_id( $reciprocal_name );
				if ( '' === $rfid ) {
					$rfid = 'rel_' . $source_db_id;
				}
				$base_rfid = $rfid;
				$suffix    = 2;
				while ( isset( $taken[ $rfid ] ) ) {
					$rfid = $base_rfid . '_' . $suffix;
					++$suffix;
				}
				$source_ids[]                               = $rfid;
				$planned_schema[ $idx ]['reciprocalFieldId'] = $rfid;
				unset( $planned_schema[ $idx ]['reciprocalName'] );
				$planned_schema[] = array(
					'id'                => $rfid,
					'name'              => $reciprocal_name,
					'type'              => 'relation',
					'options'           => array(),
					'default'           => array(),
					'targetDb'          => $source_db_id,
					'reciprocalFieldId' => $field['id'],
				);
				continue;
			}

			if ( ! isset( $target_updates[ $target_db ] ) ) {
				$snapshot = wp_mem_databases_snapshot_target_schema( $target_db );
				if ( is_wp_error( $snapshot ) ) {
					return $snapshot;
				}
				$target_updates[ $target_db ] = $snapshot;
			}

			$rfid = wp_mem_databases_sanitize_id( $reciprocal_name );
			if ( '' === $rfid ) {
				$rfid = 'rel_' . ( $source_db_id > 0 ? $source_db_id : 'db' );
			}
			$base_rfid = $rfid;
			$suffix    = 2;
			while ( isset( $target_updates[ $target_db ]['map'][ $rfid ] ) ) {
				$rfid = $base_rfid . '_' . $suffix;
				++$suffix;
			}

			$new_target_field                               = array(
				'id'                => $rfid,
				'name'              => $reciprocal_name,
				'type'              => 'relation',
				'options'           => array(),
				'default'           => array(),
				'targetDb'          => (int) $source_db_id,
				'reciprocalFieldId' => $field['id'],
			);
			$target_updates[ $target_db ]['next'][]         = $new_target_field;
			$target_updates[ $target_db ]['map'][ $rfid ]   = $new_target_field;
			$planned_schema[ $idx ]['reciprocalFieldId']    = $rfid;
			unset( $planned_schema[ $idx ]['reciprocalName'] );
			continue;
		}

		if ( '' !== $reciprocal_id ) {
			$target_snapshot = null;
			if ( isset( $target_updates[ $target_db ] ) ) {
				$target_schema = $target_updates[ $target_db ]['next'];
			} elseif ( $source_db_id > 0 && $target_db === $source_db_id ) {
				$target_schema = $planned_schema;
			} else {
				$target_snapshot = wp_mem_databases_snapshot_target_schema( $target_db );
				if ( is_wp_error( $target_snapshot ) ) {
					return $target_snapshot;
				}
				$target_schema = $target_snapshot['next'];
			}
			$target_map = wp_mem_databases_schema_map( $target_schema );

			if ( ! isset( $target_map[ $reciprocal_id ] ) || 'relation' !== ( $target_map[ $reciprocal_id ]['type'] ?? '' ) ) {
				return new WP_Error(
					'invalid_reciprocal_field',
					__( 'The specified reciprocal field does not exist on the target database.', 'wp-mem' ),
					array( 'status' => 422 )
				);
			}
			$existing_target_db    = (int) ( $target_map[ $reciprocal_id ]['targetDb'] ?? 0 );
			$existing_target_recip = wp_mem_databases_sanitize_id( (string) ( $target_map[ $reciprocal_id ]['reciprocalFieldId'] ?? '' ) );
			if ( $source_db_id > 0 && $existing_target_db !== $source_db_id ) {
				return new WP_Error(
					'invalid_reciprocal_field',
					__( 'The specified reciprocal field points to a different database.', 'wp-mem' ),
					array( 'status' => 422 )
				);
			}
			if ( '' !== $existing_target_recip && $existing_target_recip !== $field['id'] ) {
				return new WP_Error(
					'invalid_reciprocal_field',
					__( 'The specified reciprocal field is already paired with another relation.', 'wp-mem' ),
					array( 'status' => 422 )
				);
			}
			if ( '' === $existing_target_recip && ( $source_db_id <= 0 || $target_db !== $source_db_id ) ) {
				if ( ! wp_mem_databases_can_edit_post( $target_post ) ) {
					return new WP_Error(
						'wp_mem_reciprocal_forbidden',
						__( 'You need edit access to both databases to create a two-way relation.', 'wp-mem' ),
						array( 'status' => 403 )
					);
				}
				if ( ! isset( $target_updates[ $target_db ] ) ) {
					$target_updates[ $target_db ] = is_array( $target_snapshot )
						? $target_snapshot
						: wp_mem_databases_snapshot_target_schema( $target_db );
					if ( is_wp_error( $target_updates[ $target_db ] ) ) {
						return $target_updates[ $target_db ];
					}
				}
				foreach ( $target_updates[ $target_db ]['next'] as &$tfield ) {
					if ( (string) ( $tfield['id'] ?? '' ) === $reciprocal_id ) {
						$tfield['reciprocalFieldId']                  = $field['id'];
						$target_updates[ $target_db ]['map'][ $reciprocal_id ] = $tfield;
						break;
					}
				}
				unset( $tfield );
			}
		}

		unset( $planned_schema[ $idx ]['reciprocalName'] );
	}

	return array(
		'schema'         => $planned_schema,
		'target_updates' => $target_updates,
	);
}

/**
 * Commit planned target database schema updates with target schemaVersion CAS
 * verification and full rollback (schema and version) on conflict or failure (#55).
 *
 * @param array<int, array<string, mixed>> $target_updates Planned target schema mutations.
 * @param int                              $source_db_id   Source database ID.
 * @param array<int, array<string, mixed>> $committed_out  Optional output list of committed entries for caller-side rollback.
 * @return true|WP_Error
 */
function wp_mem_databases_commit_reciprocal_schema( array $target_updates, int $source_db_id, array &$committed_out = array() ): bool|WP_Error {
	$committed     = array();
	$committed_out = array();

	$rollback_or_error = static function ( array $committed_entries, WP_Error $error ): mixed {
		if ( ! empty( $committed_entries ) && ! wp_mem_databases_rollback_reciprocal_commits( $committed_entries ) ) {
			return new WP_Error(
				'wp_mem_reciprocal_rollback_failed',
				__( 'Could not complete the reciprocal schema update or restore earlier target changes. Reload both databases to verify their properties.', 'wp-mem' ),
				array( 'status' => 500 )
			);
		}
		return $error;
	};

	foreach ( $target_updates as $target_db => $update ) {
		$target_db   = (int) $target_db;
		$next_schema = $update['next'];
		foreach ( $next_schema as &$tfield ) {
			if ( 'relation' === ( $tfield['type'] ?? '' ) && 0 === (int) ( $tfield['targetDb'] ?? 0 ) ) {
				$tfield['targetDb'] = (int) $source_db_id;
			}
		}
		unset( $tfield );

		if ( $next_schema === $update['original'] ) {
			continue;
		}

		$target_post = get_post( $target_db );
		if ( ! ( $target_post instanceof WP_Post ) || 'wp_mem_db' !== $target_post->post_type || ! wp_mem_databases_can_edit_post( $target_post ) ) {
			return $rollback_or_error(
				$committed,
				new WP_Error(
					'wp_mem_reciprocal_forbidden',
					__( 'You need edit access to both databases to create a two-way relation.', 'wp-mem' ),
					array( 'status' => 403 )
				)
			);
		}

		$expected_target_version = (int) ( $update['version'] ?? 0 );
		if ( $expected_target_version < 1 ) {
			return $rollback_or_error(
				$committed,
				new WP_Error(
					'stale_schema',
					__( 'A related target database schema changed while saving. Reload before saving.', 'wp-mem' ),
					array( 'status' => 409 )
				)
			);
		}

		if ( function_exists( 'wp_mem_schema_commit' ) ) {
			$result = wp_mem_schema_commit(
				$target_db,
				$expected_target_version,
				$next_schema,
				__( 'A related target database schema changed while saving. Reload before saving.', 'wp-mem' )
			);
			if ( is_wp_error( $result ) ) {
				if ( 'stale_schema' === $result->get_error_code() ) {
					return $rollback_or_error( $committed, $result );
				}
				return $rollback_or_error(
					$committed,
					new WP_Error(
						'wp_mem_reciprocal_save_failed',
						__( 'Could not save the reciprocal relation on the target database. No changes were kept.', 'wp-mem' ),
						array( 'status' => 500 )
					)
				);
			}
			$committed[] = $result;
			continue;
		}

		if ( wp_mem_schema_version( $target_db ) !== $expected_target_version ) {
			return $rollback_or_error(
				$committed,
				new WP_Error(
					'stale_schema',
					__( 'A related target database schema changed while saving. Reload before saving.', 'wp-mem' ),
					array( 'status' => 409 )
				)
			);
		}
		$saved = update_post_meta( $target_db, '_wp_mem_db_schema', $next_schema );
		if ( false === $saved ) {
			return $rollback_or_error(
				$committed,
				new WP_Error(
					'wp_mem_reciprocal_save_failed',
					__( 'Could not save the reciprocal relation on the target database. No changes were kept.', 'wp-mem' ),
					array( 'status' => 500 )
				)
			);
		}
		$committed[] = array(
			'db_id'  => $target_db,
			'schema' => $update['original'],
		);
	}

	$committed_out = $committed;
	return true;
}

/**
 * Load entry templates for a database (#56, #57).
 *
 * @param int $db_id Database ID.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_databases_get_templates( int $db_id ): array {
	$templates = get_post_meta( (int) $db_id, '_wp_mem_db_templates', true );
	return is_array( $templates ) ? array_values( $templates ) : array();
}

/**
 * Evaluate a single filter rule against a formatted record (#50, #51).
 *
 * @param array<string, mixed>                $record          Formatted record.
 * @param array<string, mixed>                $rule            Filter rule.
 * @param array<string, array<string, mixed>> $schema_map      Schema map.
 */
function wp_mem_databases_matches_filter( array $record, array $rule, array $schema_map, int $current_user_id ): bool {
	$field_id = (string) ( $rule['field'] ?? '' );
	$op       = (string) ( $rule['op'] ?? '' );
	$target   = $rule['value'] ?? '';
	$field    = $schema_map[ $field_id ] ?? null;
	if ( ! $field ) {
		return true;
	}

	$type = (string) $field['type'];
	$val  = $record['fields'][ $field_id ] ?? null;

	$is_empty = ( null === $val || '' === $val || ( is_array( $val ) && empty( $val ) ) );
	if ( 'is_empty' === $op ) {
		return $is_empty;
	}
	if ( 'is_not_empty' === $op ) {
		return ! $is_empty;
	}

	switch ( $type ) {
		case 'date':
			$target_str = is_scalar( $target ) ? (string) $target : '';
			if ( $is_empty || ! is_string( $val ) || '' === $target_str ) {
				return false;
			}
			$cmp = strcmp( $val, $target_str );
			if ( 'on' === $op ) {
				return 0 === $cmp;
			}
			if ( 'before' === $op ) {
				return $cmp < 0;
			}
			if ( 'after' === $op ) {
				return $cmp > 0;
			}
			if ( 'on_or_before' === $op ) {
				return $cmp <= 0;
			}
			if ( 'on_or_after' === $op ) {
				return $cmp >= 0;
			}
			return false;

		case 'number':
			if ( $is_empty || is_bool( $val ) || ! is_numeric( $val ) || is_bool( $target ) || ! is_numeric( $target ) || ! is_finite( (float) $target ) ) {
				return false;
			}
			$a = (float) $val;
			$b = (float) $target;
			if ( 'eq' === $op ) {
				return $a === $b;
			}
			if ( 'neq' === $op ) {
				return $a !== $b;
			}
			if ( 'gt' === $op ) {
				return $a > $b;
			}
			if ( 'gte' === $op ) {
				return $a >= $b;
			}
			if ( 'lt' === $op ) {
				return $a < $b;
			}
			if ( 'lte' === $op ) {
				return $a <= $b;
			}
			return false;

		case 'person':
			$val_id = is_numeric( $val ) ? (int) $val : 0;
			if ( 'is_me' === $op ) {
				return $current_user_id > 0 && $val_id === $current_user_id;
			}
			if ( 'is_not_me' === $op ) {
				return $val_id !== $current_user_id;
			}
			$target_id = is_numeric( $target ) ? (int) $target : 0;
			if ( 'eq' === $op ) {
				return $val_id === $target_id;
			}
			if ( 'neq' === $op ) {
				return $val_id !== $target_id;
			}
			return false;

		case 'status':
			$sval = (string) $val;
			if ( 'eq' === $op ) {
				return $sval === (string) $target;
			}
			if ( 'neq' === $op ) {
				return $sval !== (string) $target;
			}
			if ( 'in' === $op ) {
				$list = is_array( $target ) ? $target : array_map( 'trim', explode( ',', (string) $target ) );
				$list = array_values( array_filter( array_map( 'strval', $list ), static fn( $item ) => '' !== $item ) );
				return ! empty( $list ) && in_array( $sval, $list, true );
			}
			if ( 'not_in' === $op ) {
				$list = is_array( $target ) ? $target : array_map( 'trim', explode( ',', (string) $target ) );
				$list = array_values( array_filter( array_map( 'strval', $list ), static fn( $item ) => '' !== $item ) );
				return empty( $list ) || ! in_array( $sval, $list, true );
			}
			return false;

		case 'tags':
			$list = is_array( $val ) ? $val : array();
			if ( 'contains' === $op ) {
				return in_array( (string) $target, $list, true );
			}
			if ( 'not_contains' === $op ) {
				return ! in_array( (string) $target, $list, true );
			}
			return false;

		case 'relation':
			$ids = is_array( $val ) ? array_map( 'intval', $val ) : array();
			$tid = (int) $target;
			if ( 'contains' === $op ) {
				return in_array( $tid, $ids, true );
			}
			if ( 'not_contains' === $op ) {
				return ! in_array( $tid, $ids, true );
			}
			return false;

		case 'boolean':
			$expected = wp_mem_databases_validate_field_value( $field, $target );
			if ( $is_empty || ! $expected['ok'] || null === $expected['value'] ) {
				return false;
			}
			return 'eq' === $op ? $val === $expected['value'] : $val !== $expected['value'];

		case 'text':
		default:
			$sval = strtolower( (string) $val );
			$stgt = strtolower( (string) $target );
			if ( 'eq' === $op ) {
				return $sval === $stgt;
			}
			if ( 'neq' === $op ) {
				return $sval !== $stgt;
			}
			if ( 'contains' === $op ) {
				return '' === $stgt || false !== strpos( $sval, $stgt );
			}
			if ( 'not_contains' === $op ) {
				return '' !== $stgt && false === strpos( $sval, $stgt );
			}
			return false;
	}
}

/**
 * Format a record WP_Post for REST responses, resolving accessible relations and metadata.
 *
 * @param WP_Post                          $post   Page post.
 * @param int                              $db_id  Database ID.
 * @param array<int, array<string, mixed>> $schema Database schema.
 * @param bool                             $include_content Include raw/rendered content.
 * @return array<string, mixed>
 */
function wp_mem_databases_format_record( WP_Post $post, int $db_id, array $schema, bool $include_content = false ): array {
	$raw_fields = get_post_meta( $post->ID, '_wp_mem_fields', true );
	if ( ! is_array( $raw_fields ) ) {
		$raw_fields = array();
	}

	$fields             = array();
	$resolved_relations = array();

	foreach ( $schema as $def ) {
		$fid = $def['id'];
		$val = array_key_exists( $fid, $raw_fields ) ? $raw_fields[ $fid ] : ( $def['default'] ?? null );

		if ( 'relation' === $def['type'] ) {
			$ids      = is_array( $val ) ? array_values( array_unique( array_filter( array_map( 'intval', $val ) ) ) ) : array();
			$resolved = array();
			$clean_ids = array();
			foreach ( $ids as $tid ) {
				$tpost = get_post( $tid );
				if ( $tpost instanceof WP_Post && in_array( $tpost->post_type, array( 'page', 'wp_mem_record' ), true ) && (int) get_post_meta( $tid, '_wp_mem_db', true ) === (int) $def['targetDb'] && wp_mem_permissions_can_read_document( $tpost, 0, WP_Mem_Document_Read_Policy::LoginEditOnlyPageOrRecord ) ) {
					$clean_ids[] = $tid;
					$resolved[]  = array(
						'id'    => $tid,
						'title' => '' !== $tpost->post_title ? $tpost->post_title : __( 'Untitled', 'wp-mem' ),
					);
				}
			}
			$fields[ $fid ]             = $clean_ids;
			$resolved_relations[ $fid ] = $resolved;
		} elseif ( 'tags' === $def['type'] ) {
			$fields[ $fid ] = is_array( $val ) ? array_values( $val ) : array();
		} elseif ( 'person' === $def['type'] ) {
			$fields[ $fid ] = is_numeric( $val ) && (int) $val > 0 ? (int) $val : null;
		} elseif ( 'boolean' === $def['type'] ) {
			$fields[ $fid ] = wp_mem_databases_validate_field_value( $def, $val )['value'];
		} elseif ( 'number' === $def['type'] ) {
			$fields[ $fid ] = ( null !== $val && '' !== $val && is_numeric( $val ) ) ? ( ( floor( (float) $val ) === (float) $val ) ? (int) $val : (float) $val ) : null;
		} else {
			$fields[ $fid ] = null === $val ? '' : (string) $val;
		}
	}

	$creator_id = (int) $post->post_author;
	$creator    = $creator_id > 0 ? get_userdata( $creator_id ) : false;

	$last_editor_id = (int) get_post_meta( $post->ID, '_wp_mem_last_editor', true );
	if ( $last_editor_id <= 0 ) {
		$last_editor_id = (int) get_post_meta( $post->ID, '_edit_last', true );
	}
	if ( $last_editor_id <= 0 ) {
		$last_editor_id = $creator_id;
	}
	$last_editor = $last_editor_id > 0 ? get_userdata( $last_editor_id ) : false;

	$rev = (int) get_post_meta( $post->ID, '_wp_mem_record_rev', true );
	if ( $rev <= 0 ) {
		$rev = 1;
	}

	$modified_meta = (string) get_post_meta( $post->ID, '_wp_mem_modified_at', true );
	$modified_at   = '' !== $modified_meta
		? $modified_meta
		: (string) ( $post->post_modified_gmt && '0000-00-00 00:00:00' !== $post->post_modified_gmt ? $post->post_modified_gmt : $post->post_modified );

	$record = array(
		'id'                => (int) $post->ID,
		'dbId'              => (int) $db_id,
		'title'             => '' !== $post->post_title ? $post->post_title : __( 'Untitled', 'wp-mem' ),
		'postStatus'        => (string) $post->post_status,
		'canEdit'           => wp_mem_databases_can_edit_post( $post ),
		'fields'            => $fields,
		'resolvedRelations' => $resolved_relations,
		'creator'           => array(
			'id'   => $creator_id,
			'name' => $creator ? $creator->display_name : __( 'Unknown', 'wp-mem' ),
		),
		'lastEditor'        => array(
			'id'   => $last_editor_id,
			'name' => $last_editor ? $last_editor->display_name : __( 'Unknown', 'wp-mem' ),
		),
		'createdAt'         => (string) ( $post->post_date_gmt && '0000-00-00 00:00:00' !== $post->post_date_gmt ? $post->post_date_gmt : $post->post_date ),
		'modifiedAt'        => $modified_at,
		'revision'          => $rev,
		'searchText'        => wp_strip_all_tags( (string) $post->post_content ),
	);

	$record['preview'] = '' !== $record['searchText'] ? wp_html_excerpt( $record['searchText'], 110, '…' ) : '';
	if ( $include_content ) {
		$record['content'] = (string) $post->post_content;
	}

	return $record;
}

/**
 * Format a database WP_Post for REST responses.
 *
 * @param WP_Post $db_post     Database post.
 * @param bool    $with_counts Whether to count accessible records.
 * @return array<string, mixed>
 */
function wp_mem_databases_format_database( WP_Post $db_post, bool $with_counts = false ): array {
	$schema       = wp_mem_databases_get_schema( $db_post->ID );
	$all_views    = wp_mem_databases_get_all_views( $db_post->ID, $schema );
	$views        = wp_mem_databases_visible_views_for_user( $all_views );
	$default_view = (string) get_post_meta( $db_post->ID, '_wp_mem_db_default_view', true );
	if ( ! in_array( $default_view, array_column( $views, 'id' ), true ) && ! empty( $views ) ) {
		$default_view = (string) $views[0]['id'];
	}

	// Normalize effective layout and workspace link on visible views.
	$views          = wp_mem_databases_format_views( $views, $db_post->ID, $schema );
	$title_column   = (string) get_post_meta( $db_post->ID, '_wp_mem_title_column', true );
	$title_field_id = wp_mem_databases_resolve_title_field_id( $db_post->ID, $schema );

	$data = array(
		'id'              => (int) $db_post->ID,
		'title'           => '' !== $db_post->post_title ? $db_post->post_title : __( 'Untitled database', 'wp-mem' ),
		'titleColumn'     => '' !== $title_column ? $title_column : 'Title',
		'titleFieldId'    => $title_field_id,
		'postStatus'      => (string) $db_post->post_status,
		'slug'            => (string) $db_post->post_name,
		'description'     => wp_strip_all_tags( (string) $db_post->post_content ),
		'canEdit'         => wp_mem_databases_can_edit_post( $db_post ),
		'canCreateRecord' => wp_mem_databases_can_create_record( $db_post ),
		'fields'          => wp_mem_databases_format_schema_for_reader( $schema ),
		'schemaVersion'   => wp_mem_schema_version( $db_post->ID ),
		'views'           => $views,
		'defaultViewId'   => $default_view,
		'presets'         => wp_mem_databases_get_presets( $db_post->ID ),
		'templates'       => wp_mem_databases_format_templates( $db_post->ID, wp_mem_databases_get_templates( $db_post->ID ), $schema ),
		'link'            => wp_mem_databases_view_link( $db_post->ID ),
	);

	if ( $with_counts ) {
		$records = wp_mem_index_ready( $db_post->ID ) ? wp_mem_index_matches( $db_post->ID, $schema, array(), array(), '', array( 'field' => '' ) ) : null;
		$records ??= wp_mem_databases_query_accessible_record_posts( $db_post->ID );
		$data['recordCount'] = count( $records );
	}

	return $data;
}

/**
 * Fetch all record posts in a database that the current user is allowed to read.
 *
 * @param int $db_id Database ID.
 * @return WP_Post[]
 */
function wp_mem_databases_query_accessible_record_posts( int $db_id ): array {
	if ( wp_mem_index_ready( $db_id ) ) {
		$matches = wp_mem_index_matches( $db_id, wp_mem_databases_get_schema( $db_id ), array(), array(), '', array( 'field' => '' ) );
		if ( null !== $matches ) {
			return array_map( 'get_post', array_keys( $matches ) );
		}
	}
	$posts = get_posts(
		array(
			'post_type'      => array( 'page', 'wp_mem_record' ),
			'post_status'    => array( 'publish', 'private', 'draft', 'pending', 'future' ),
			'posts_per_page' => -1,
			'meta_key'       => '_wp_mem_db',
			'meta_value'     => (int) $db_id,
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'no_found_rows'  => true,
		)
	);

	$allowed = array();
	foreach ( $posts as $post ) {
		if ( (int) get_post_meta( $post->ID, '_wp_mem_db', true ) !== (int) $db_id ) {
			continue;
		}
		if ( wp_mem_permissions_can_read_document( $post, 0, WP_Mem_Document_Read_Policy::LoginEditOnlyPageOrRecord ) ) {
			$allowed[] = $post;
		}
	}

	return $allowed;
}

/**
 * List minimal user directory (ID and display_name only) for person field pickers.
 *
 * @return array<int, array{id: int, name: string}>
 */
function wp_mem_databases_list_people(): array {
	if ( function_exists( 'wp_mem_guest_is_scoped_guest' ) && wp_mem_guest_is_scoped_guest() ) {
		$current = wp_get_current_user();
		if ( ! ( $current instanceof WP_User ) || (int) $current->ID <= 0 ) {
			return array();
		}
		return array(
			array(
				'id'   => (int) $current->ID,
				'name' => '' !== trim( (string) $current->display_name ) ? (string) $current->display_name : (string) $current->user_login,
			),
		);
	}

	$users  = get_users(
		array(
			'fields'  => array( 'ID', 'display_name' ),
			'orderby' => 'display_name',
			'order'   => 'ASC',
			'number'  => 200,
		)
	);
	$people = array();
	foreach ( $users as $user ) {
		$people[] = array(
			'id'   => (int) $user->ID,
			'name' => (string) $user->display_name,
		);
	}
	return $people;
}

/**
 * Query, filter, sort and paginate accessible records for a database view (#49–53, #58).
 *
 * @param WP_Post              $db_post Database post.
 * @param array<string, mixed> $args    Query arguments.
 * @param bool $export Return all matching records for server-side export.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_databases_execute_view_query( WP_Post $db_post, array $args = array(), bool $export = false ): array|WP_Error {
	$schema     = wp_mem_databases_get_schema( $db_post->ID );
	$all_views  = wp_mem_databases_get_all_views( $db_post->ID, $schema );
	$view_id    = trim( sanitize_text_field( (string) ( $args['viewId'] ?? '' ) ) );

	$active_view = wp_mem_databases_resolve_requested_view( $db_post->ID, $schema, $view_id );
	if ( is_wp_error( $active_view ) ) {
		return $active_view;
	}

	$visible_views = wp_mem_databases_visible_views_for_user( $all_views );
	if ( null === $active_view ) {
		$default_id = (string) get_post_meta( $db_post->ID, '_wp_mem_db_default_view', true );
		foreach ( $visible_views as $candidate ) {
			if ( $candidate['id'] === $default_id ) {
				$active_view = $candidate;
				break;
			}
		}
		if ( null === $active_view && ! empty( $visible_views ) ) {
			$active_view = $visible_views[0];
		}
	}

	if ( is_array( $active_view ) ) {
		$active_view = wp_mem_databases_format_view( $active_view, $db_post->ID, $schema );
	}

	// Combine view filters + ad-hoc filters + preset filters.
	$filters         = is_array( $active_view['filters'] ?? null ) ? $active_view['filters'] : array();
	$replace_filters = wp_mem_databases_parse_bool_flag( $args['replaceFilters'] ?? false );
	if ( isset( $args['filters'] ) && is_array( $args['filters'] ) ) {
		$validated = wp_mem_databases_validate_filters( $args['filters'], $schema );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}
		$filters = $replace_filters ? $validated : array_merge( $filters, $validated );
	} elseif ( $replace_filters ) {
		$filters = array();
	}

	$preset_id     = trim( (string) ( $args['presetId'] ?? '' ) );
	$active_preset = wp_mem_databases_resolve_requested_preset( $db_post->ID, $schema, $preset_id );
	if ( is_wp_error( $active_preset ) ) {
		return $active_preset;
	}
	if ( is_array( $active_preset ) && ! empty( $active_preset['filters'] ) ) {
		$filters = array_merge( $filters, $active_preset['filters'] );
	}

	$sort = is_array( $active_view['sort'] ?? null ) ? $active_view['sort'] : array();
	if ( isset( $args['sort'] ) && is_array( $args['sort'] ) ) {
		$validated_sort = wp_mem_databases_validate_sort( $args['sort'], $schema );
		if ( is_wp_error( $validated_sort ) ) {
			return $validated_sort;
		}
		$sort = $validated_sort;
	}

	$search = trim( (string) ( $args['search'] ?? '' ) );
	$layout_override = wp_mem_databases_normalize_embed_layout( $args['layout'] ?? '' );
	$query_args_for_window = $args;
	$query_args_for_window['layout'] = $layout_override;
	$window = wp_mem_record_window( $active_view, $schema, $query_args_for_window, $export );
	if ( is_wp_error( $window ) ) {
		return $window;
	}
	if ( ! $export && is_array( $active_view ) ) {
		$active_view['effectiveLayout'] = $window['layout'];
	}
	if ( $window['field'] ) {
		$active_view[ 'calendar' === $window['layout'] ? 'dateField' : 'statusField' ] = $window['field'];
	}
	$matches = null;
	if ( wp_mem_index_ready( $db_post->ID ) ) {
		$matches = wp_mem_index_matches( $db_post->ID, $schema, $filters, $sort, $search, $window );
	}
	if ( null === $matches ) {
		$matches = wp_mem_record_meta_matches( $db_post->ID, $schema, $filters, $sort, $search, $window );
	}
	list( $ids, $pagination ) = wp_mem_record_page( $matches, $window, $args, $active_view, $export );
	$records = array();
	foreach ( $ids as $id ) {
		$record = wp_mem_databases_format_record( get_post( $id ), $db_post->ID, $schema );
		unset( $record['searchText'] );
		$records[] = $record;
	}
	return array( 'activeView' => $active_view, 'records' => $records, 'pagination' => $pagination );
}

function wp_mem_record_matches( mixed $record, array $filters, array $schema_map, string $search ): mixed {
	if ( '' !== $search ) {
		$text = array( $record['title'], $record['searchText'] );
		foreach ( $record['fields'] as $fid => $value ) {
			$type = (string) ( $schema_map[ $fid ]['type'] ?? '' );
			if ( 'relation' === $type ) {
				foreach ( ( $record['resolvedRelations'][ $fid ] ?? array() ) as $rel ) {
					if ( is_array( $rel ) && ! empty( $rel['title'] ) ) {
						$text[] = (string) $rel['title'];
					}
				}
			} elseif ( 'person' === $type ) {
				$uid = is_numeric( $value ) ? (int) $value : 0;
				if ( $uid > 0 ) {
					$user = get_userdata( $uid );
					if ( $user && '' !== (string) $user->display_name ) {
						$text[] = (string) $user->display_name;
					}
				}
			} else {
				$text[] = is_array( $value ) ? implode( ' ', $value ) : (string) $value;
			}
		}
		$haystack = implode( "\n", $text );
		$found    = function_exists( 'mb_stripos' ) ? mb_stripos( $haystack, $search ) : stripos( $haystack, $search );
		if ( false === $found ) {
			return false;
		}
	}
	foreach ( $filters as $rule ) {
		if ( ! wp_mem_databases_matches_filter( $record, $rule, $schema_map, get_current_user_id() ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Sort formatted records in place using validated sort rules, empty values last,
 * and deterministic record ID tie-breaking (#58, #577).
 *
 * Shared by the metadata fallback and indexed relation sorts so both paths agree
 * without exposing inaccessible relation targets.
 *
 * @param array<int, array<string, mixed>>    $records    Formatted records to sort in place.
 * @param array<int, array<string, string>>   $sort       Validated sort rules.
 * @param array<string, array<string, mixed>> $schema_map Schema map keyed by field ID.
 */
function wp_mem_databases_sort_records( array &$records, array $sort, array $schema_map ): void {
	usort(
		$records,
		static function ( mixed $a, mixed $b ) use ( $sort, $schema_map ): mixed {
			foreach ( $sort as $rule ) {
				$field = $rule['field'];
				$dir   = ( 'desc' === ( $rule['direction'] ?? 'asc' ) ) ? -1 : 1;

				if ( in_array( $field, array( 'title', 'createdAt', 'modifiedAt', 'id' ), true ) ) {
					$va = $a[ $field ] ?? '';
					$vb = $b[ $field ] ?? '';
				} else {
					$va = $a['fields'][ $field ] ?? null;
					$vb = $b['fields'][ $field ] ?? null;
				}

				$a_empty = ( null === $va || '' === $va || array() === $va );
				$b_empty = ( null === $vb || '' === $vb || array() === $vb );
				if ( $a_empty && $b_empty ) {
					continue;
				}
				if ( $a_empty ) {
					return 1;
				}
				if ( $b_empty ) {
					return -1;
				}

				$type = $schema_map[ $field ]['type'] ?? ( 'id' === $field ? 'number' : 'text' );
				if ( 'boolean' === $type || 'number' === $type || 'person' === $type ) {
					$cmp = (float) $va <=> (float) $vb;
				} else {
					$sa  = is_array( $va ) ? implode( ',', $va ) : (string) $va;
					$sb  = is_array( $vb ) ? implode( ',', $vb ) : (string) $vb;
					$cmp = strcasecmp( $sa, $sb );
				}

				if ( 0 !== $cmp ) {
					return $cmp * $dir;
				}
			}

			return (int) $a['id'] <=> (int) $b['id'];
		}
	);
}


function wp_mem_record_meta_matches( int $db_id, array $schema, array $filters, array $sort, string $search, array $window ): mixed {
	$schema_map = wp_mem_databases_schema_map( $schema );
	$matched = array();
	foreach ( wp_mem_databases_query_accessible_record_posts( $db_id ) as $post ) {
		$record = wp_mem_databases_format_record( $post, $db_id, $schema );
		if ( wp_mem_record_matches( $record, $filters, $schema_map, $search ) ) {
			$matched[] = $record;
		}
	}
	// Sort full filtered result set before slicing, breaking ties deterministically by record ID (#58).
	wp_mem_databases_sort_records( $matched, $sort, $schema_map );

	$matches = array();
	foreach ( $matched as $record ) {
		$value = $record['fields'][ $window['field'] ] ?? '';
		if ( 'calendar' === $window['layout'] && wp_mem_databases_is_valid_date( $value )
			&& ( $value < $window['start'] || $value > $window['end'] ) ) {
			continue;
		}
		$matches[ $record['id'] ] = (string) $value;
	}
	return $matches;
}

/**
 * Write a single post meta value and distinguish genuine write failures from no-op updates.
 *
 * WordPress `update_post_meta()` returns `false` both when the stored value is unchanged
 * and when the database write fails. Checking whether the serialized value already matches
 * lets callers treat genuine storage failures as errors without false positives.
 *
 * @param mixed  $value    Unslashed value to store.
 * @param bool   $slash    Whether to wp_slash() the value before writing.
 * @return bool True if the meta now holds `$value`, false if writing failed.
 */
function wp_mem_databases_write_post_meta( int $post_id, string $meta_key, mixed $value, bool $slash = false ): bool {
	$had_meta = function_exists( 'metadata_exists' ) ? metadata_exists( 'post', $post_id, $meta_key ) : false;
	if ( $had_meta ) {
		$existing = get_post_meta( $post_id, $meta_key, true );
		if ( maybe_serialize( $existing ) === maybe_serialize( $value ) ) {
			return true;
		}
	}
	$written = update_post_meta( $post_id, $meta_key, $slash ? wp_slash( $value ) : $value );
	return false !== $written;
}

/**
 * Restore a single post meta key to its previously snapshotted state during rollback.
 *
 * @param bool   $had_meta  Whether the key existed prior to the failed write.
 * @param mixed  $old_value Previous unslashed value when `$had_meta` is true.
 * @param bool   $slash     Whether to wp_slash() `$old_value` when restoring.
 */
function wp_mem_databases_restore_post_meta( int $post_id, string $meta_key, bool $had_meta, mixed $old_value, bool $slash = false ): void {
	if ( $had_meta ) {
		update_post_meta( $post_id, $meta_key, $slash ? wp_slash( $old_value ) : $old_value );
	} else {
		delete_post_meta( $post_id, $meta_key );
	}
}

/**
 * Normalize a relation field value into a unique list of positive integer record IDs.
 *
 * @param mixed $raw Raw stored field value.
 * @return int[]
 */
function wp_mem_databases_normalize_relation_id_list( mixed $raw ): array {
	if ( ! is_array( $raw ) ) {
		return array();
	}
	$ids = array();
	foreach ( $raw as $item ) {
		$id = (int) $item;
		if ( $id > 0 && ! in_array( $id, $ids, true ) ) {
			$ids[] = $id;
		}
	}
	return $ids;
}

/**
 * Surgically add or remove a single ID in one relation field using revision CAS retries,
 * preserving all other fields, metadata, and concurrent relation links.
 *
 * @param int           $record_id   Record whose relation field should be adjusted.
 * @param string        $field_id    Relation field ID on `$record_id`.
 * @param int           $linked_id   Related record ID to add or remove.
 * @param bool|callable $should_link True/false, or a zero-arg callable evaluated fresh on each attempt under lock.
 * @return bool True if the relation field now reflects `$should_link`, false on storage error.
 */
function wp_mem_databases_adjust_relation_link_cas( int $record_id, string $field_id, int $linked_id, bool|callable $should_link ): bool {
	$record_id = (int) $record_id;
	$linked_id = (int) $linked_id;
	$field_id  = (string) $field_id;
	if ( $record_id <= 0 || $linked_id <= 0 || '' === $field_id ) {
		return false;
	}

	for ( $attempt = 0; $attempt < 8; $attempt++ ) {
		$lock = function_exists( 'wp_mem_record_lock' ) ? wp_mem_record_lock( $record_id ) : array( 'local' => true );
		if ( false === $lock ) {
			continue;
		}
		try {
			$want_link = is_callable( $should_link ) ? (bool) $should_link() : (bool) $should_link;
			if ( function_exists( 'clean_post_cache' ) ) {
				clean_post_cache( $record_id );
			}
			$cur_rev = function_exists( 'wp_mem_record_get_revision' )
				? wp_mem_record_get_revision( $record_id, true )
				: max( 1, (int) get_post_meta( $record_id, '_wp_mem_record_rev', true ) );
			$raw_fields = get_post_meta( $record_id, '_wp_mem_fields', true );
			$fields     = is_array( $raw_fields ) ? $raw_fields : array();
			$list       = wp_mem_databases_normalize_relation_id_list( $fields[ $field_id ] ?? array() );
			$has_link   = in_array( $linked_id, $list, true );

			if ( $has_link === $want_link ) {
				return true;
			}

			if ( $want_link ) {
				$list[] = $linked_id;
			} else {
				$list = array_values(
					array_filter(
						$list,
						static fn( $id ) => (int) $id !== $linked_id
					)
				);
			}
			$fields[ $field_id ] = $list;

			$next_rev = $cur_rev + 1;
			$claimed  = function_exists( 'wp_mem_record_compare_and_swap_revision' )
				? wp_mem_record_compare_and_swap_revision( $record_id, $cur_rev, $next_rev )
				: true;
			if ( ! $claimed ) {
				continue;
			}

			if ( wp_mem_databases_write_post_meta( $record_id, '_wp_mem_fields', $fields, true ) ) {
				if ( function_exists( 'clean_post_cache' ) ) {
					clean_post_cache( $record_id );
				}
				return true;
			}

			// Never decrement _wp_mem_record_rev; leave the revision monotonic after a storage failure.
			if ( function_exists( 'clean_post_cache' ) ) {
				clean_post_cache( $record_id );
			}
			return false;
		} finally {
			if ( empty( $lock['local'] ) && function_exists( 'wp_mem_record_unlock' ) ) {
				wp_mem_record_unlock( $lock );
			}
		}
	}

	return false;
}

/**
 * Reconcile a source record's reciprocal relation links against live target state
 * when a concurrent edit on the source prevented full snapshot rollback.
 *
 * Must run after target rollback completes so both link directions converge
 * symmetrically without discarding newer unrelated edits or links on the source.
 *
 * @param int                              $record_id  Source record ID.
 * @param array<string, mixed>             $old_fields Source fields prior to the failed write.
 * @param array<string, mixed>             $new_fields Source fields attempted by the failed write.
 * @param array<int, array<string, mixed>> $schema     Source database schema.
 */
function wp_mem_databases_repair_source_reciprocal_links( int $record_id, array $old_fields, array $new_fields, array $schema ): void {
	$record_id = (int) $record_id;
	if ( $record_id <= 0 ) {
		return ;
	}

		$target_has_backlink = static function ( mixed $tid, mixed $reciprocal_id ) use ( $record_id ): mixed {
		$tid = (int) $tid;
		if ( $tid <= 0 ) {
			return false;
		}
		if ( function_exists( 'clean_post_cache' ) ) {
			clean_post_cache( $tid );
		}
		$tpost = get_post( $tid );
		if ( ! ( $tpost instanceof WP_Post ) || ! in_array( $tpost->post_type, array( 'page', 'wp_mem_record' ), true ) ) {
			return false;
		}
		$tfields = get_post_meta( $tid, '_wp_mem_fields', true );
		$t_links = is_array( $tfields ) ? wp_mem_databases_normalize_relation_id_list( $tfields[ $reciprocal_id ] ?? array() ) : array();
		return in_array( $record_id, $t_links, true );
	};

	foreach ( $schema as $field ) {
		if ( 'relation' !== ( $field['type'] ?? '' ) ) {
			continue;
		}
		$fid           = (string) ( $field['id'] ?? '' );
		$reciprocal_id = (string) ( $field['reciprocalFieldId'] ?? '' );
		$target_db     = (int) ( $field['targetDb'] ?? 0 );
		if ( '' === $fid || '' === $reciprocal_id || $target_db <= 0 ) {
			continue;
		}
		$old_ids = wp_mem_databases_normalize_relation_id_list( $old_fields[ $fid ] ?? array() );
		$new_ids = wp_mem_databases_normalize_relation_id_list( $new_fields[ $fid ] ?? array() );
		$touched = array_values( array_unique( array_merge( array_diff( $new_ids, $old_ids ), array_diff( $old_ids, $new_ids ) ) ) );

		foreach ( $touched as $tid ) {
			wp_mem_databases_adjust_relation_link_cas(
				$record_id,
				$fid,
				(int) $tid,
				static fn() => $target_has_backlink( $tid, $reciprocal_id )
			);
		}
	}
}

/**
 * Roll back previously modified reciprocal target records conditionally after a failure.
 *
 * Always checks and advances the target's revision monotonically via CAS before restoring
 * a snapshot, so revisions never move backward and newer committed edits are never overwritten.
 * When `$undo_deltas` is true (source already moved on due to a concurrent edit), undoes this
 * failed write's target deltas before the caller repairs the source links against live targets.
 * Otherwise reconciles against fresh persisted source state.
 *
 * @param array<int, array<string, mixed>> $applied       Snapshots keyed by target post ID.
 * @param int                              $source_id     Source record ID.
 * @param bool                             $source_exists Whether the source record still exists.
 * @param bool                             $undo_deltas   Whether to undo applied deltas directly rather than matching current source state.
 */
function wp_mem_databases_rollback_reciprocal_targets( array $applied, int $source_id = 0, bool $source_exists = true, bool $undo_deltas = false ): void {
	$source_id = (int) $source_id;

	$read_source_state = static function () use ( $source_id, $source_exists ): mixed {
		if ( ! $source_exists || $source_id <= 0 ) {
			return array(
				'exists' => false,
				'fields' => array(),
			);
		}
		if ( function_exists( 'clean_post_cache' ) ) {
			clean_post_cache( $source_id );
		}
		$source_post = get_post( $source_id );
		if ( ! ( $source_post instanceof WP_Post ) ) {
			return array(
				'exists' => false,
				'fields' => array(),
			);
		}
		$raw_source_fields = get_post_meta( $source_id, '_wp_mem_fields', true );
		return array(
			'exists' => true,
			'fields' => is_array( $raw_source_fields ) ? $raw_source_fields : array(),
		);
	};

	foreach ( array_reverse( $applied, true ) as $tid => $snapshot ) {
		$tid = (int) $tid;
		if ( $tid <= 0 || $tid === $source_id ) {
			continue;
		}

		$deltas          = is_array( $snapshot['deltas'] ?? null ) ? $snapshot['deltas'] : array();
		$target_prev_rev = isset( $snapshot['prev_rev'] ) ? max( 1, (int) $snapshot['prev_rev'] ) : ( ! empty( $snapshot['had_rev'] ) ? max( 1, (int) $snapshot['rev'] ) : 1 );
		$target_bumped   = isset( $snapshot['bumped_rev'] ) ? (int) $snapshot['bumped_rev'] : 0;
		$touches         = isset( $snapshot['touches'] ) ? (int) $snapshot['touches'] : 1;
		$uninterrupted   = empty( $snapshot['concurrent_intervened'] )
			&& $touches > 0
			&& $target_bumped === $target_prev_rev + $touches;

		$full_restored = false;
		if ( $uninterrupted && $target_bumped > $target_prev_rev ) {
			$lock = function_exists( 'wp_mem_record_lock' ) ? wp_mem_record_lock( $tid ) : array( 'local' => true );
			if ( false !== $lock ) {
				try {
					$can_restore_snapshot = true;
					if ( ! $undo_deltas ) {
						// Re-read fresh source state under the target lock before deciding whether pre-sync matches.
						$source_state = $read_source_state();
						foreach ( $deltas as $delta ) {
							$source_field = (string) ( $delta['source_field'] ?? '' );
							$was_linked   = ( 'removed' === ( $delta['mode'] ?? '' ) );
							$now_linked   = $source_state['exists'] && '' !== $source_field
								&& in_array( $tid, wp_mem_databases_normalize_relation_id_list( $source_state['fields'][ $source_field ] ?? array() ), true );
							if ( $now_linked !== $was_linked ) {
								$can_restore_snapshot = false;
								break;
							}
						}
					}

					// Advance target revision monotonically via CAS before restoring snapshot.
					if ( $can_restore_snapshot ) {
						$reverted = function_exists( 'wp_mem_record_compare_and_swap_revision' )
							? wp_mem_record_compare_and_swap_revision( $tid, $target_bumped, $target_bumped + 1 )
							: false;
						if ( $reverted ) {
							wp_mem_databases_restore_post_meta(
								$tid,
								'_wp_mem_fields',
								! empty( $snapshot['had_fields'] ),
								$snapshot['fields'] ?? array(),
								true
							);
							if ( ! empty( $snapshot['touched_meta'] ) ) {
								wp_mem_databases_restore_post_meta(
									$tid,
									'_wp_mem_last_editor',
									! empty( $snapshot['had_last_editor'] ),
									$snapshot['last_editor'] ?? 0,
									false
								);
								wp_mem_databases_restore_post_meta(
									$tid,
									'_wp_mem_modified_at',
									! empty( $snapshot['had_modified_at'] ),
									$snapshot['modified_at'] ?? '',
									false
								);
							}
							if ( function_exists( 'clean_post_cache' ) ) {
								clean_post_cache( $tid );
							}
							$full_restored = true;
						}
					}
				} finally {
					if ( empty( $lock['local'] ) && function_exists( 'wp_mem_record_unlock' ) ) {
						wp_mem_record_unlock( $lock );
					}
				}
			}
		}

		if ( $full_restored ) {
			continue;
		}

		// A newer edit already committed on this target (or between multi-touch writes, or source moved on).
		// Preserve all newer committed fields, metadata, and revisions; only adjust
		// this source record's own reverse-link membership monotonically.
		foreach ( array_reverse( $deltas ) as $delta ) {
			$rfid         = (string) ( $delta['field'] ?? '' );
			$source_field = (string) ( $delta['source_field'] ?? '' );
			$delta_src_id = (int) ( $delta['source_id'] ?? $source_id );
			if ( '' === $rfid || $delta_src_id <= 0 ) {
				continue;
			}
			if ( $undo_deltas ) {
				$want_link = ( 'removed' === ( $delta['mode'] ?? '' ) );
				wp_mem_databases_adjust_relation_link_cas( $tid, $rfid, $delta_src_id, $want_link );
			} else {
				wp_mem_databases_adjust_relation_link_cas(
					$tid,
					$rfid,
					$delta_src_id,
					static function () use ( $read_source_state, $source_field, $tid ): mixed {
						$state = $read_source_state();
						return $state['exists'] && '' !== $source_field
							&& in_array( $tid, wp_mem_databases_normalize_relation_id_list( $state['fields'][ $source_field ] ?? array() ), true );
					}
				);
			}
		}
	}
}

/**
 * Synchronize reciprocal relation links on target records atomically with conditional rollback (#55).
 *
 * @param int                                   $record_id      Source record ID.
 * @param array<string, mixed>                  $old_fields     Previous fields.
 * @param array<string, mixed>                  $new_fields     Next fields.
 * @param array<int, array<string, mixed>>      $schema         Source schema.
 * @param bool                                  $defer_rollback When true, return applied snapshots via `$applied_out` so caller can coordinate rollback.
 * @param array<int, array<string, mixed>>|null $applied_out    Optional output map of applied target snapshots.
 * @return true|WP_Error
 */
function wp_mem_databases_sync_reciprocal_relations( int $record_id, array $old_fields, array $new_fields, array $schema, bool $defer_rollback = false, ?array &$applied_out = null ): bool|WP_Error {
	$plan = array();

	foreach ( $schema as $field ) {
		if ( 'relation' !== ( $field['type'] ?? '' ) ) {
			continue;
		}
		$fid           = $field['id'];
		$reciprocal_id = (string) ( $field['reciprocalFieldId'] ?? '' );
		$target_db     = (int) ( $field['targetDb'] ?? 0 );
		if ( '' === $reciprocal_id || $target_db <= 0 ) {
			continue;
		}

		if ( function_exists( 'clean_post_cache' ) ) {
			clean_post_cache( $target_db );
		}
		$target_schema = wp_mem_databases_schema_map( wp_mem_databases_get_schema( $target_db ) );
		if ( ! isset( $target_schema[ $reciprocal_id ] ) || 'relation' !== ( $target_schema[ $reciprocal_id ]['type'] ?? '' ) ) {
			continue;
		}

		$old_ids = is_array( $old_fields[ $fid ] ?? null ) ? array_values( array_unique( array_map( 'intval', $old_fields[ $fid ] ) ) ) : array();
		$new_ids = is_array( $new_fields[ $fid ] ?? null ) ? array_values( array_unique( array_map( 'intval', $new_fields[ $fid ] ) ) ) : array();

		$added   = array_values( array_diff( $new_ids, $old_ids ) );
		$removed = array_values( array_diff( $old_ids, $new_ids ) );

		$valid_removed = array();
		foreach ( $added as $tid ) {
			if ( function_exists( 'clean_post_cache' ) ) {
				clean_post_cache( $tid );
			}
			$tpost = get_post( $tid );
			if ( ! ( $tpost instanceof WP_Post ) || ! in_array( $tpost->post_type, array( 'page', 'wp_mem_record' ), true ) || (int) get_post_meta( $tid, '_wp_mem_db', true ) !== $target_db ) {
				return new WP_Error(
					'wp_mem_reciprocal_target_unavailable',
					__( 'A related record is no longer available for this reciprocal relation.', 'wp-mem' ),
					array( 'status' => 409 )
				);
			}
			if ( ! wp_mem_databases_can_edit_post( $tpost ) ) {
				return new WP_Error(
					'wp_mem_reciprocal_forbidden',
					__( 'You do not have permission to update a related record for this reciprocal relation.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}
		}

		foreach ( $removed as $tid ) {
			if ( function_exists( 'clean_post_cache' ) ) {
				clean_post_cache( $tid );
			}
			$tpost = get_post( $tid );
			if ( ! ( $tpost instanceof WP_Post ) || ! in_array( $tpost->post_type, array( 'page', 'wp_mem_record' ), true ) ) {
				continue;
			}
			if ( ! wp_mem_databases_can_edit_post( $tpost ) ) {
				return new WP_Error(
					'wp_mem_reciprocal_forbidden',
					__( 'You do not have permission to update a related record for this reciprocal relation.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}
			$valid_removed[] = $tid;
		}

		if ( ! empty( $added ) || ! empty( $valid_removed ) ) {
			$plan[] = array(
				'sourceFieldId'     => $fid,
				'targetDb'          => $target_db,
				'reciprocalFieldId' => $reciprocal_id,
				'added'             => $added,
				'removed'           => $valid_removed,
			);
		}
	}

	$applied     = array();
	$applied_out = array();

	$fail_sync = static function ( WP_Error $error ) use ( &$applied, &$applied_out, $defer_rollback, $record_id ): mixed {
		if ( $defer_rollback ) {
			$applied_out = $applied;
		} else {
			wp_mem_databases_rollback_reciprocal_targets( $applied, (int) $record_id, true );
		}
		return $error;
	};

	foreach ( $plan as $step ) {
		$source_fid = (string) $step['sourceFieldId'];
		$target_db  = (int) $step['targetDb'];
		$rfid       = $step['reciprocalFieldId'];

		foreach ( array( 'added', 'removed' ) as $mode ) {
			foreach ( $step[ $mode ] as $tid ) {
				$tid  = (int) $tid;
				$lock = function_exists( 'wp_mem_record_lock' )
					? wp_mem_record_lock(
						$tid,
						$tid === (int) $record_id ? array( 'reentrant' => true ) : array()
					)
					: array( 'local' => true );
				if ( false === $lock ) {
					return $fail_sync(
						new WP_Error(
							'wp_mem_revision_conflict',
							__( 'A related record is currently being updated by someone else. Please retry.', 'wp-mem' ),
							array( 'status' => 409 )
						)
					);
				}

				$step_error = null;
				try {
					if ( function_exists( 'clean_post_cache' ) ) {
						clean_post_cache( $target_db );
						clean_post_cache( $tid );
					}
					$tpost = get_post( $tid );
					if ( ! ( $tpost instanceof WP_Post ) || ! in_array( $tpost->post_type, array( 'page', 'wp_mem_record' ), true ) ) {
						if ( 'added' === $mode ) {
							$step_error = new WP_Error(
								'wp_mem_reciprocal_target_unavailable',
								__( 'A related record is no longer available for this reciprocal relation.', 'wp-mem' ),
								array( 'status' => 409 )
							);
						}
					} elseif ( ! wp_mem_databases_can_edit_post( $tpost ) ) {
						$step_error = new WP_Error(
							'wp_mem_reciprocal_forbidden',
							__( 'You do not have permission to update a related record for this reciprocal relation.', 'wp-mem' ),
							array( 'status' => 403 )
						);
					} else {
						$had_fields_meta = function_exists( 'metadata_exists' ) ? metadata_exists( 'post', $tid, '_wp_mem_fields' ) : false;
						$raw_tfields     = get_post_meta( $tid, '_wp_mem_fields', true );
						if ( ! ( 'removed' === $mode && ! is_array( $raw_tfields ) ) ) {
							$tfields = is_array( $raw_tfields ) ? $raw_tfields : array();
							$list    = wp_mem_databases_normalize_relation_id_list( $tfields[ $rfid ] ?? array() );

							if ( 'added' === $mode ) {
								if ( ! in_array( (int) $record_id, $list, true ) ) {
									$list[] = (int) $record_id;
								}
							} else {
								$list = array_values(
									array_filter(
										$list,
										static fn( $id ) => (int) $id !== (int) $record_id
									)
								);
							}

							$tfields[ $rfid ] = $list;
							if ( ! ( $had_fields_meta && maybe_serialize( $raw_tfields ) === maybe_serialize( $tfields ) ) ) {
								$first_touch = ! isset( $applied[ $tid ] );
								$prev_rev    = function_exists( 'wp_mem_record_get_revision' )
									? wp_mem_record_get_revision( $tid, true )
									: max( 1, (int) get_post_meta( $tid, '_wp_mem_record_rev', true ) );

								if ( $first_touch ) {
									$had_rev         = function_exists( 'metadata_exists' ) ? metadata_exists( 'post', $tid, '_wp_mem_record_rev' ) : false;
									$old_rev         = $had_rev ? get_post_meta( $tid, '_wp_mem_record_rev', true ) : null;
									$had_last_editor = function_exists( 'metadata_exists' ) ? metadata_exists( 'post', $tid, '_wp_mem_last_editor' ) : false;
									$old_last_editor = $had_last_editor ? get_post_meta( $tid, '_wp_mem_last_editor', true ) : null;
									$had_modified_at = function_exists( 'metadata_exists' ) ? metadata_exists( 'post', $tid, '_wp_mem_modified_at' ) : false;
									$old_modified_at = $had_modified_at ? get_post_meta( $tid, '_wp_mem_modified_at', true ) : null;
									$snapshot        = array(
										'had_fields'            => $had_fields_meta,
										'fields'                => $raw_tfields,
										'had_rev'               => $had_rev,
										'rev'                   => $old_rev,
										'prev_rev'              => $prev_rev,
										'bumped_rev'            => null,
										'touches'               => 0,
										'concurrent_intervened' => false,
										'touched_meta'          => false,
										'had_last_editor'       => $had_last_editor,
										'last_editor'           => $old_last_editor,
										'had_modified_at'       => $had_modified_at,
										'modified_at'           => $old_modified_at,
										'deltas'                => array(),
									);
								}

								// Claim target revision CAS BEFORE writing target fields so concurrent edits
								// cannot race with this write window.
								$claimed_rev       = null;
								$expected_next_rev = $first_touch
									? $prev_rev + 1
									: ( isset( $applied[ $tid ]['bumped_rev'] ) ? (int) $applied[ $tid ]['bumped_rev'] + 1 : $prev_rev + 1 );
								if ( $tid !== (int) $record_id ) {
									$claimed_rev = function_exists( 'wp_mem_record_increment_revision' )
										? wp_mem_record_increment_revision( $tid )
										: false;
									if ( false === $claimed_rev ) {
										$step_error = new WP_Error(
											'wp_mem_reciprocal_sync_failed',
											__( 'Could not update the revision of a related record.', 'wp-mem' ),
											array( 'status' => 500 )
										);
									}
								}

								if ( null === $step_error ) {
									$written = wp_mem_databases_write_post_meta( $tid, '_wp_mem_fields', $tfields, true );
									if ( ! $written ) {
										// Never decrement _wp_mem_record_rev; leave the revision monotonic after a write failure.
										if ( function_exists( 'clean_post_cache' ) ) {
											clean_post_cache( $tid );
										}
										$step_error = new WP_Error(
											'wp_mem_reciprocal_sync_failed',
											__( 'Could not update a related record for this reciprocal relation.', 'wp-mem' ),
											array( 'status' => 500 )
										);
									} else {
										if ( $first_touch ) {
											$applied[ $tid ] = $snapshot;
										}
										$applied[ $tid ]['deltas'][] = array(
											'field'        => $rfid,
											'source_field' => $source_fid,
											'mode'         => $mode,
											'source_id'    => (int) $record_id,
										);
										if ( null !== $claimed_rev ) {
											if ( (int) $claimed_rev !== $expected_next_rev ) {
												$applied[ $tid ]['concurrent_intervened'] = true;
											}
											$applied[ $tid ]['touches']      = (int) $applied[ $tid ]['touches'] + 1;
											$applied[ $tid ]['bumped_rev']   = (int) $claimed_rev;
											$applied[ $tid ]['touched_meta'] = true;
											update_post_meta( $tid, '_wp_mem_last_editor', get_current_user_id() );
											update_post_meta( $tid, '_wp_mem_modified_at', current_time( 'mysql', true ) );
										}
									}
								}
							}
						}
					}
				} finally {
					if ( empty( $lock['local'] ) && function_exists( 'wp_mem_record_unlock' ) ) {
						wp_mem_record_unlock( $lock );
					}
				}

				if ( null !== $step_error ) {
					return $fail_sync( $step_error );
				}
			}
		}
	}

	$applied_out = $applied;
	return true;
}


function wp_mem_databases_register_rest_routes(): void {
	$ns            = 'wp-mem/v1';
	$creation_args = array( 'visibility' => wp_mem_databases_creation_visibility_schema( 'workspace' ) );
	$id_arg        = array(
		'type'              => 'integer',
		'required'          => true,
		'validate_callback' => 'rest_validate_request_arg',
		'sanitize_callback' => 'absint',
	);
	$token_arg     = array(
		'type'              => 'string',
		'required'          => true,
		'validate_callback' => 'rest_validate_request_arg',
		'sanitize_callback' => 'sanitize_text_field',
	);
	$db_args       = array( 'id' => $id_arg );
	$view_args     = array(
		'id'     => $id_arg,
		'viewId' => $token_arg,
	);
	$preset_args   = array(
		'id'       => $id_arg,
		'presetId' => $token_arg,
	);
	$template_args = array(
		'id'         => $id_arg,
		'templateId' => $token_arg,
	);
	$record_args   = array(
		'id'       => $id_arg,
		'recordId' => $id_arg,
	);
	$mutation_args = array(
		'name'       => array(
			'type'              => 'string',
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => 'sanitize_text_field',
		),
		'visibility' => array(
			'type'              => 'string',
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => 'sanitize_key',
		),
		'title'      => array(
			'type'              => 'string',
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => 'sanitize_text_field',
		),
		'fields'     => array(
			'type'              => 'object',
			'validate_callback' => 'rest_validate_request_arg',
		),
		'revision'   => array(),
	);

	register_rest_route(
		$ns,
		'/databases',
		array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'wp_mem_databases_rest_list',
				'permission_callback' => 'wp_mem_databases_rest_auth',
				'args'                => array(),
			),
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'wp_mem_databases_rest_create',
				'permission_callback' => 'wp_mem_databases_rest_auth',
				'args'                => $creation_args,
			),
		)
	);

	register_rest_route(
		$ns,
		'/databases/(?P<id>\d+)',
		array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'wp_mem_databases_rest_get',
				'permission_callback' => 'wp_mem_databases_rest_auth',
				'args'                => array_merge(
					$db_args,
					array(
						'filters'        => array(),
						'sort'           => array(),
						'lanePages'      => array(),
						'month'          => array(
							'type'              => 'string',
							'validate_callback' => 'rest_validate_request_arg',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'dateField'      => array(
							'type'              => 'string',
							'validate_callback' => 'rest_validate_request_arg',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'layout'         => array(
							'type'              => 'string',
							'validate_callback' => 'rest_validate_request_arg',
							'default'           => '',
							'sanitize_callback' => 'sanitize_key',
						),
						'viewId'         => array(
							'type'              => 'string',
							'validate_callback' => 'rest_validate_request_arg',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'search'         => array(
							'type'              => 'string',
							'validate_callback' => 'rest_validate_request_arg',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'presetId'       => array(
							'type'              => 'string',
							'validate_callback' => 'rest_validate_request_arg',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'page'           => array(
							'type'              => 'integer',
							'validate_callback' => 'rest_validate_request_arg',
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
						'perPage'        => array(
							'type'              => 'integer',
							'validate_callback' => 'rest_validate_request_arg',
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
						'replaceFilters' => array(
							'type'    => 'boolean',
							'validate_callback' => 'rest_validate_request_arg',
							'default' => false,
						),
					)
				),
			),
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => 'wp_mem_databases_rest_update',
				'permission_callback' => 'wp_mem_databases_rest_auth',
				'args'                => array_merge(
					$db_args,
					array(
						'title'         => array(
							'type'              => 'string',
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'description'   => array(
							'type'              => 'string',
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'sanitize_textarea_field',
						),
						'defaultViewId' => array(
							'type'              => 'string',
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'fields'        => array(),
					)
				),
			),
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => 'wp_mem_databases_rest_delete',
				'permission_callback' => 'wp_mem_databases_rest_auth',
				'args'                => $db_args,
			),
		)
	);

	register_rest_route(
		$ns,
		'/databases/(?P<id>\d+)/views',
		array(
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'wp_mem_databases_rest_create_view',
				'permission_callback' => 'wp_mem_databases_rest_auth',
				'args'                => array_merge( $db_args, $mutation_args ),
			),
		)
	);

	register_rest_route(
		$ns,
		'/databases/(?P<id>\d+)/views/(?P<viewId>[a-zA-Z0-9_-]+)',
		array(
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => 'wp_mem_databases_rest_update_view',
				'permission_callback' => 'wp_mem_databases_rest_auth',
				'args'                => array_merge( $view_args, $mutation_args ),
			),
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => 'wp_mem_databases_rest_delete_view',
				'permission_callback' => 'wp_mem_databases_rest_auth',
				'args'                => $view_args,
			),
		)
	);

	register_rest_route(
		$ns,
		'/databases/(?P<id>\d+)/presets',
		array(
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'wp_mem_databases_rest_create_preset',
				'permission_callback' => 'wp_mem_databases_rest_auth',
				'args'                => array_merge(
					$db_args,
					array(
						'name'       => array(
							'type'              => 'string',
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'visibility' => array(
							'type'              => 'string',
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'sanitize_key',
						),
						'filters'    => array(),
					)
				),
			),
		)
	);

	register_rest_route(
		$ns,
		'/databases/(?P<id>\d+)/presets/(?P<presetId>[a-zA-Z0-9_-]+)',
		array(
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => 'wp_mem_databases_rest_update_preset',
				'permission_callback' => 'wp_mem_databases_rest_auth',
				'args'                => array_merge(
					$preset_args,
					array(
						'name'       => array(
							'type'              => 'string',
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'visibility' => array(
							'type'              => 'string',
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'sanitize_key',
						),
						'filters'    => array(),
					)
				),
			),
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => 'wp_mem_databases_rest_delete_preset',
				'permission_callback' => 'wp_mem_databases_rest_auth',
				'args'                => $preset_args,
			),
		)
	);

	register_rest_route(
		$ns,
		'/databases/(?P<id>\d+)/templates',
		array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'wp_mem_databases_rest_list_templates',
				'permission_callback' => 'wp_mem_databases_rest_auth',
				'args'                => $db_args,
			),
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'wp_mem_databases_rest_create_template',
				'permission_callback' => 'wp_mem_databases_rest_auth',
				'args'                => array_merge(
					$db_args,
					array(
						'name'     => array(
							'type'              => 'string',
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'defaults' => array(
							'type' => 'object',
							'validate_callback' => 'rest_validate_request_arg',
						),
					)
				),
			),
		)
	);

	register_rest_route(
		$ns,
		'/databases/(?P<id>\d+)/templates/(?P<templateId>[a-zA-Z0-9_-]+)',
		array(
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => 'wp_mem_databases_rest_update_template',
				'permission_callback' => 'wp_mem_databases_rest_auth',
				'args'                => array_merge(
					$template_args,
					array(
						'name'     => array(
							'type'              => 'string',
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'defaults' => array(
							'type' => 'object',
							'validate_callback' => 'rest_validate_request_arg',
						),
					)
				),
			),
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => 'wp_mem_databases_rest_delete_template',
				'permission_callback' => 'wp_mem_databases_rest_auth',
				'args'                => $template_args,
			),
		)
	);

	register_rest_route(
		$ns,
		'/databases/(?P<id>\d+)/records',
		array(
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'wp_mem_databases_rest_create_record',
				'permission_callback' => 'wp_mem_databases_rest_auth',
				'args'                => array_merge(
					$creation_args,
					$db_args,
					array(
						'title'  => array(
							'type'              => 'string',
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'fields' => array(
							'type' => 'object',
							'validate_callback' => 'rest_validate_request_arg',
						),
					)
				),
			),
		)
	);

	register_rest_route(
		$ns,
		'/databases/(?P<id>\d+)/records/(?P<recordId>\d+)',
		array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'wp_mem_databases_rest_get_record',
				'permission_callback' => 'wp_mem_databases_rest_auth',
				'args'                => $record_args,
			),
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => 'wp_mem_databases_rest_update_record',
				'permission_callback' => 'wp_mem_databases_rest_auth',
				'args'                => array_merge(
					$record_args,
					array(
						'title'    => array(
							'type'              => 'string',
							'validate_callback' => 'rest_validate_request_arg',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'fields'   => array(
							'type' => 'object',
							'validate_callback' => 'rest_validate_request_arg',
						),
						'revision' => array(),
					)
				),
			),
		)
	);

	register_rest_route(
		$ns,
		'/databases/(?P<id>\d+)/relation-options',
		array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'wp_mem_databases_rest_relation_options',
				'permission_callback' => 'wp_mem_databases_rest_auth',
				'args'                => array_merge(
					$db_args,
					array(
						'search' => array(
							'type'              => 'string',
							'validate_callback' => 'rest_validate_request_arg',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
					)
				),
			),
		)
	);

	register_rest_route(
		$ns,
		'/records/(?P<recordId>\d+)/context',
		array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'wp_mem_databases_rest_record_context',
				'permission_callback' => 'wp_mem_databases_rest_auth',
				'args'                => array(
					'recordId' => $id_arg,
				),
			),
		)
	);

	register_rest_route(
		$ns,
		'/documents/(?P<pageId>\d+)/embed',
		array(
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => 'wp_mem_databases_rest_update_embed',
				'permission_callback' => 'wp_mem_databases_rest_auth',
				'args'                => array(
					'pageId'         => $id_arg,
					'databaseId'     => array(
						'type'              => 'integer',
						'validate_callback' => 'rest_validate_request_arg',
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
					'previousViewId' => array(
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'viewId'         => array(
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'occurrence'     => array(
						'type'              => 'integer',
						'validate_callback' => 'rest_validate_request_arg',
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
				),
			),
		)
	);
}

/**
 * Helper: load a database post or return 404/403 WP_Error.
 *
 * @param int    $db_id Database ID.
 * @param string $mode  read|edit.
 */
function wp_mem_databases_load_db_or_error( int $db_id, string $mode = 'read' ): WP_Post|WP_Error {
	$db = get_post( (int) $db_id );
	if ( ! ( $db instanceof WP_Post ) || 'wp_mem_db' !== $db->post_type || 'trash' === $db->post_status ) {
		return new WP_Error( 'wp_mem_db_not_found', __( 'Database not found.', 'wp-mem' ), array( 'status' => 404 ) );
	}
	if ( 'edit' === $mode ) {
		if ( ! wp_mem_databases_can_edit_post( $db ) ) {
			return new WP_Error( 'wp_mem_db_forbidden', __( 'You do not have permission to edit this database.', 'wp-mem' ), array( 'status' => 403 ) );
		}
	} elseif ( ! wp_mem_databases_can_read( $db ) ) {
		return new WP_Error( 'wp_mem_db_forbidden', __( 'You do not have access to this database.', 'wp-mem' ), array( 'status' => 403 ) );
	}
	return $db;
}


function wp_mem_databases_rest_list(): WP_REST_Response {
	$posts = get_posts(
		array(
			'post_type'      => 'wp_mem_db',
			'post_status'    => array( 'publish', 'private', 'draft' ),
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
			'no_found_rows'  => true,
		)
	);

	$databases = array();
	foreach ( $posts as $post ) {
		if ( wp_mem_databases_can_read( $post ) ) {
			$databases[] = wp_mem_databases_format_database( $post, true );
		}
	}

	return rest_ensure_response(
		array(
			'databases' => $databases,
			'canCreate' => wp_mem_databases_can_create_db(),
		)
	);
}


function wp_mem_databases_rest_create( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	if ( ! wp_mem_databases_can_create_db() ) {
		return new WP_Error( 'wp_mem_db_forbidden', __( 'You do not have permission to create databases.', 'wp-mem' ), array( 'status' => 403 ) );
	}

	$params      = $request->get_json_params();
	$params      = is_array( $params ) ? $params : $request->get_params();
	$title       = sanitize_text_field( (string) ( $params['title'] ?? '' ) );
	$description = sanitize_textarea_field( (string) ( $params['description'] ?? '' ) );

	if ( '' === trim( $title ) ) {
		return new WP_Error( 'invalid_title', __( 'Please provide a database name.', 'wp-mem' ), array( 'status' => 422 ) );
	}

	if ( isset( $params['fields'] ) && is_array( $params['fields'] ) && ! empty( $params['fields'] ) ) {
		$schema = wp_mem_databases_validate_schema( $params['fields'] );
		if ( is_wp_error( $schema ) ) {
			return $schema;
		}
	} else {
		$schema = wp_mem_databases_default_schema();
	}

	// Enforce two-sided reciprocal permissions BEFORE locking or creating the source database (#55).
	$target_lock_ids = wp_mem_databases_collect_reciprocal_lock_ids( $schema, 0 );
	if ( is_wp_error( $target_lock_ids ) ) {
		return $target_lock_ids;
	}

	$locks = array();
	if ( ! empty( $target_lock_ids ) ) {
		$locks = wp_mem_databases_lock_schemas( $target_lock_ids );
		if ( false === $locks ) {
			return new WP_Error(
				'stale_schema',
				__( 'A related target database schema changed while saving. Reload before saving.', 'wp-mem' ),
				array( 'status' => 409 )
			);
		}
	}

	try {
		$plan = wp_mem_databases_plan_reciprocal_schema( $schema, 0 );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		if ( ! wp_mem_databases_target_updates_locked( $plan['target_updates'], $locks )
			|| ( ! empty( $locks ) && ! wp_mem_databases_owns_schema_locks( $locks ) ) ) {
			return new WP_Error(
				'stale_schema',
				__( 'A related target database schema changed while saving. Reload before saving.', 'wp-mem' ),
				array( 'status' => 409 )
			);
		}
		$schema = $plan['schema'];

		$post_id = wp_insert_post(
			array(
				'post_type'    => 'wp_mem_db',
				'post_title'   => $title,
				'post_content' => $description,
				'post_status'  => wp_mem_databases_creation_status( $request->get_param( 'visibility' ) ),
				'post_author'  => get_current_user_id(),
			),
			true
		);

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		$committed = wp_mem_databases_commit_reciprocal_schema( $plan['target_updates'], (int) $post_id );
		if ( is_wp_error( $committed ) ) {
			wp_delete_post( (int) $post_id, true );
			return $committed;
		}

		$views   = wp_mem_databases_default_views( $schema, get_current_user_id() );
		$presets = wp_mem_databases_default_presets( $schema, get_current_user_id() );

		$requested_layout = sanitize_key( (string) ( $params['layout'] ?? 'table' ) );
		$default_view_id  = $views[0]['id'];
		foreach ( $views as $v ) {
			if ( $v['layout'] === $requested_layout ) {
				$default_view_id = $v['id'];
				break;
			}
		}

		update_post_meta( $post_id, '_wp_mem_db_schema', $schema );
		update_post_meta( $post_id, '_wp_mem_db_views', $views );
		update_post_meta( $post_id, '_wp_mem_db_default_view', $default_view_id );
		update_post_meta( $post_id, '_wp_mem_db_presets', $presets );
		update_post_meta( $post_id, '_wp_mem_db_templates', array() );
	} finally {
		if ( ! empty( $locks ) ) {
			wp_mem_databases_unlock_schemas( $locks );
		}
	}

	$db_post = get_post( $post_id );
	return new WP_REST_Response(
		array(
			'database' => wp_mem_databases_format_database( $db_post, true ),
		),
		201
	);
}

/**
 * Read a REST route URL parameter without letting JSON body fields shadow it.
 *
 * @param string          $key     Route parameter name.
 */
function wp_mem_databases_route_param( WP_REST_Request $request, string $key ): mixed {
	$url_params = $request->get_url_params();
	return array_key_exists( $key, $url_params ) ? $url_params[ $key ] : $request[ $key ];
}


function wp_mem_databases_rest_get( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$db = wp_mem_databases_load_db_or_error( (int) wp_mem_databases_route_param( $request, 'id' ), 'read' );
	if ( is_wp_error( $db ) ) {
		return $db;
	}

	$filters = null;
	if ( $request->has_param( 'filters' ) ) {
		$raw_filters = $request->get_param( 'filters' );
		if ( is_string( $raw_filters ) && '' !== trim( $raw_filters ) ) {
			$decoded = json_decode( $raw_filters, true );
			$filters = is_array( $decoded ) ? $decoded : array();
		} elseif ( is_array( $raw_filters ) ) {
			$filters = $raw_filters;
		}
	}

	$sort = null;
	if ( $request->has_param( 'sort' ) ) {
		$raw_sort = $request->get_param( 'sort' );
		if ( is_string( $raw_sort ) && '' !== trim( $raw_sort ) ) {
			$decoded = json_decode( $raw_sort, true );
			$sort    = is_array( $decoded ) ? $decoded : array();
		} elseif ( is_array( $raw_sort ) ) {
			$sort = $raw_sort;
		}
	}

	$lanes = $request->get_param( 'lanePages' );
	$lanes = is_string( $lanes ) ? json_decode( $lanes, true ) : $lanes;
	$query_args = array(
		'lanePages'      => is_array( $lanes ) ? $lanes : array(),
		'month'          => (string) $request->get_param( 'month' ),
		'dateField'      => (string) $request->get_param( 'dateField' ),
		'layout'         => (string) $request->get_param( 'layout' ),
		'viewId'         => (string) $request->get_param( 'viewId' ),
		'search'         => (string) $request->get_param( 'search' ),
		'presetId'       => (string) $request->get_param( 'presetId' ),
		'page'           => (int) $request->get_param( 'page' ),
		'perPage'        => (int) $request->get_param( 'perPage' ),
		'replaceFilters' => wp_mem_databases_parse_bool_flag( $request->get_param( 'replaceFilters' ) ),
	);
	if ( null !== $filters ) {
		$query_args['filters'] = $filters;
	}
	if ( null !== $sort ) {
		$query_args['sort'] = $sort;
	}

	$result = wp_mem_databases_execute_view_query( $db, $query_args );
	if ( is_wp_error( $result ) ) {
		return $result;
	}

	return rest_ensure_response(
		array(
			'database'   => wp_mem_databases_format_database( $db, false ),
			'activeView' => $result['activeView'],
			'records'    => $result['records'],
			'pagination' => $result['pagination'],
			'people'     => wp_mem_databases_list_people(),
		)
	);
}


function wp_mem_databases_rest_update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$db = wp_mem_databases_load_db_or_error( (int) wp_mem_databases_route_param( $request, 'id' ), 'edit' );
	if ( is_wp_error( $db ) ) {
		return $db;
	}

	$params = $request->get_json_params();
	$params = is_array( $params ) ? $params : $request->get_params();

	$post_update = array( 'ID' => $db->ID );
	$needs_post  = false;

	if ( array_key_exists( 'defaultViewId', $params ) ) {
		$views = wp_mem_databases_get_all_views( $db->ID, wp_mem_databases_get_schema( $db->ID ) );
		if ( ! in_array( $params['defaultViewId'], wp_mem_databases_shared_view_ids( $views ), true ) ) {
			return new WP_Error( 'invalid_default_view', __( 'Choose a shared view as the database default.', 'wp-mem' ), array( 'status' => 422 ) );
		}
	}

	if ( array_key_exists( 'title', $params ) ) {
		$title = sanitize_text_field( (string) $params['title'] );
		if ( '' === trim( $title ) ) {
			return new WP_Error( 'invalid_title', __( 'Database title cannot be empty.', 'wp-mem' ), array( 'status' => 422 ) );
		}
		$post_update['post_title'] = $title;
		$needs_post                = true;
	}

	if ( array_key_exists( 'description', $params ) ) {
		$post_update['post_content'] = sanitize_textarea_field( (string) $params['description'] );
		$needs_post                  = true;
	}

	$has_fields              = array_key_exists( 'fields', $params );
	$expected_schema_version = null;
	$validated_schema        = null;
	$lock_ids                = array();

	if ( $has_fields ) {
		// Require a valid positive integer schemaVersion at the REST boundary.
		$expected_schema_version = wp_mem_databases_require_version_token(
			$params,
			'schemaVersion',
			'schema_version_required',
			__( 'Provide the current schemaVersion when updating database fields.', 'wp-mem' ),
			'invalid_schema_version',
			__( 'schemaVersion must be a positive integer.', 'wp-mem' )
		);
		if ( is_wp_error( $expected_schema_version ) ) {
			return $expected_schema_version;
		}

		$live_version = function_exists( 'wp_mem_schema_version_fresh' )
			? wp_mem_schema_version_fresh( $db->ID )
			: wp_mem_schema_version( $db->ID );
		if ( $expected_schema_version !== $live_version ) {
			return new WP_Error( 'stale_schema', __( 'The database properties have changed. Reload before saving.', 'wp-mem' ), array( 'status' => 409 ) );
		}

		$validated_schema = wp_mem_databases_validate_schema( $params['fields'] );
		if ( is_wp_error( $validated_schema ) ) {
			return $validated_schema;
		}

		// Pre-check reciprocal target permissions before locking so unauthorized
		// requests always receive 403 rather than 409 lock contention (#55).
		$target_lock_ids = wp_mem_databases_collect_reciprocal_lock_ids( $validated_schema, (int) $db->ID );
		if ( is_wp_error( $target_lock_ids ) ) {
			return $target_lock_ids;
		}
		$lock_ids = array_merge( array( (int) $db->ID ), $target_lock_ids );
	}

	if ( $has_fields ) {
		$locks = wp_mem_databases_lock_schemas( $lock_ids );
		if ( false === $locks ) {
			return new WP_Error( 'stale_schema', __( 'The database properties have changed. Reload before saving.', 'wp-mem' ), array( 'status' => 409 ) );
		}

		try {
			if ( function_exists( 'clean_post_cache' ) ) {
				clean_post_cache( (int) $db->ID );
			} elseif ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( (int) $db->ID, 'post_meta' );
			}
			$live_version = function_exists( 'wp_mem_schema_version_fresh' )
				? wp_mem_schema_version_fresh( $db->ID )
				: wp_mem_schema_version( $db->ID );
			if ( $expected_schema_version !== $live_version ) {
				return new WP_Error( 'stale_schema', __( 'The database properties have changed. Reload before saving.', 'wp-mem' ), array( 'status' => 409 ) );
			}

			// Preserve hidden relation target IDs in existing schema defaults when edited by a limited collaborator (#54).
			$existing_map = wp_mem_databases_schema_map( wp_mem_databases_get_schema( $db->ID ) );
			foreach ( $validated_schema as &$field ) {
				if ( 'relation' === ( $field['type'] ?? '' ) && is_array( $field['default'] ?? null ) ) {
					$prior = $existing_map[ $field['id'] ] ?? null;
					if ( is_array( $prior )
						&& 'relation' === ( $prior['type'] ?? '' )
						&& (int) ( $prior['targetDb'] ?? 0 ) === (int) ( $field['targetDb'] ?? 0 )
						&& is_array( $prior['default'] ?? null ) ) {
						$field['default'] = wp_mem_databases_merge_relation_ids(
							$prior['default'],
							$field['default'],
							(int) $field['targetDb']
						);
					}
				}
			}
			unset( $field );

			// Enforce two-sided reciprocal permissions and snapshot target versions under lock (#55).
			$schema_plan = wp_mem_databases_plan_reciprocal_schema( $validated_schema, (int) $db->ID );
			if ( is_wp_error( $schema_plan ) ) {
				return $schema_plan;
			}
			if ( ! wp_mem_databases_target_updates_locked( $schema_plan['target_updates'], $locks )
				|| ! wp_mem_databases_owns_schema_locks( $locks ) ) {
				return new WP_Error(
					'stale_schema',
					__( 'A related target database schema changed while saving. Reload before saving.', 'wp-mem' ),
					array( 'status' => 409 )
				);
			}

			// Persist post title/description before committing schemas so a wp_update_post()
			// error never leaves committed schema or reciprocal changes behind, and restore
			// the exact stored bytes if a subsequent schema CAS fails.
			$live_db          = get_post( (int) $db->ID );
			$prior_post_state = null;
			if ( $needs_post && ( $live_db instanceof WP_Post ) ) {
				$title_diff   = array_key_exists( 'post_title', $post_update ) && $post_update['post_title'] !== $live_db->post_title;
				$content_diff = array_key_exists( 'post_content', $post_update ) && $post_update['post_content'] !== $live_db->post_content;
				if ( $title_diff || $content_diff ) {
					$updated = wp_update_post( function_exists( 'wp_slash' ) ? wp_slash( $post_update ) : $post_update, true );
					if ( is_wp_error( $updated ) ) {
						return $updated;
					}
					$prior_post_state = array(
						'ID'           => (int) $db->ID,
						'post_title'   => (string) $live_db->post_title,
						'post_content' => (string) $live_db->post_content,
					);
				}
			} elseif ( $needs_post ) {
				$updated = wp_update_post( function_exists( 'wp_slash' ) ? wp_slash( $post_update ) : $post_update, true );
				if ( is_wp_error( $updated ) ) {
					return $updated;
				}
			}

			$committed_targets = array();
			$committed         = wp_mem_databases_commit_reciprocal_schema( $schema_plan['target_updates'], (int) $db->ID, $committed_targets );
			if ( is_wp_error( $committed ) ) {
				if ( null !== $prior_post_state && ! wp_mem_databases_restore_post_fields( $prior_post_state ) ) {
					return new WP_Error(
						'wp_mem_schema_rollback_failed',
						__( 'Could not complete the schema update or restore prior database metadata. Reload before retrying.', 'wp-mem' ),
						array( 'status' => 500 )
					);
				}
				return $committed;
			}

			$validated_schema = $schema_plan['schema'];
			if ( function_exists( 'wp_mem_schema_commit' ) ) {
				$source_commit = wp_mem_schema_commit( (int) $db->ID, $expected_schema_version, $validated_schema );
				if ( is_wp_error( $source_commit ) ) {
					$targets_rolled_back = wp_mem_databases_rollback_reciprocal_commits( $committed_targets );
					$post_rolled_back    = null === $prior_post_state || wp_mem_databases_restore_post_fields( $prior_post_state );
					if ( ! $targets_rolled_back || ! $post_rolled_back ) {
						return new WP_Error(
							'wp_mem_schema_rollback_failed',
							__( 'Could not complete the schema update or fully restore prior database state. Reload before retrying.', 'wp-mem' ),
							array( 'status' => 500 )
						);
					}
					return $source_commit;
				}
			} else {
				update_post_meta( $db->ID, '_wp_mem_db_schema', $validated_schema );
			}

			// Prune removed field IDs from views' visibleFields so views stay valid.
			$valid_ids = array_keys( wp_mem_databases_schema_map( $validated_schema ) );
			$views     = wp_mem_databases_get_all_views( $db->ID, $validated_schema );
			foreach ( $views as &$v ) {
				if ( is_array( $v['visibleFields'] ?? null ) ) {
					$v['visibleFields'] = array_values( array_intersect( $v['visibleFields'], $valid_ids ) );
				}
				foreach ( array( 'statusField', 'dateField', 'groupBy' ) as $key ) {
					if ( ! in_array( $v[ $key ] ?? '', $valid_ids, true ) ) {
						$v[ $key ] = '';
					}
				}
				foreach ( array( 'filters', 'sort' ) as $key ) {
					$allowed = 'sort' === $key ? array_merge( $valid_ids, array( 'title', 'id', 'createdAt', 'modifiedAt' ) ) : $valid_ids;
					$v[ $key ] = array_values( array_filter( $v[ $key ] ?? array(), static fn( $rule ) => in_array( $rule['field'], $allowed, true ) ) );
				}
			}
			unset( $v );
			update_post_meta( $db->ID, '_wp_mem_db_views', $views );

			// Prune removed field IDs from quick filter presets while keeping private presets intact.
			$presets = wp_mem_databases_get_all_presets( $db->ID );
			if ( ! empty( $presets ) ) {
				foreach ( $presets as &$p ) {
					if ( is_array( $p['filters'] ?? null ) ) {
						$p['filters'] = array_values(
							array_filter(
								$p['filters'],
								static fn( $rule ) => is_array( $rule ) && in_array( (string) ( $rule['field'] ?? '' ), $valid_ids, true )
							)
						);
					}
				}
				unset( $p );
				update_post_meta( $db->ID, '_wp_mem_db_presets', $presets );
			}

			// Reconcile stored entry templates against the updated schema while preserving hidden relation defaults and body blocks (#56).
			$templates = wp_mem_databases_get_templates( $db->ID );
			if ( ! empty( $templates ) ) {
				$reconciled_templates = array();
				foreach ( $templates as $tpl ) {
					if ( ! is_array( $tpl ) ) {
						continue;
					}
					$tpl['fields']          = wp_mem_databases_reconcile_template_fields( $tpl['fields'] ?? array(), $validated_schema, false );
					$reconciled_templates[] = $tpl;
				}
				update_post_meta( $db->ID, '_wp_mem_db_templates', $reconciled_templates );
			}

			if ( array_key_exists( 'defaultViewId', $params ) ) {
				update_post_meta( $db->ID, '_wp_mem_db_default_view', sanitize_text_field( (string) $params['defaultViewId'] ) );
			}
		} finally {
			wp_mem_databases_unlock_schemas( $locks );
		}
	} elseif ( $needs_post || array_key_exists( 'defaultViewId', $params ) ) {
		// Serialize metadata-only updates with the per-database lock so concurrent
		// renames cannot interleave with a schema PATCH that also carries title/description.
		$locks = wp_mem_databases_lock_schemas( array( (int) $db->ID ) );
		if ( false === $locks ) {
			return new WP_Error( 'stale_schema', __( 'The database properties have changed. Reload before saving.', 'wp-mem' ), array( 'status' => 409 ) );
		}
		try {
			if ( $needs_post ) {
				$updated = wp_update_post( function_exists( 'wp_slash' ) ? wp_slash( $post_update ) : $post_update, true );
				if ( is_wp_error( $updated ) ) {
					return $updated;
				}
			}

			if ( array_key_exists( 'defaultViewId', $params ) ) {
				update_post_meta( $db->ID, '_wp_mem_db_default_view', sanitize_text_field( (string) $params['defaultViewId'] ) );
			}
		} finally {
			wp_mem_databases_unlock_schemas( $locks );
		}
	}

	$fresh = get_post( $db->ID );
	return rest_ensure_response(
		array(
			'database' => wp_mem_databases_format_database( $fresh, true ),
		)
	);
}


function wp_mem_databases_rest_delete( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$db = wp_mem_databases_load_db_or_error( (int) wp_mem_databases_route_param( $request, 'id' ), 'edit' );
	if ( is_wp_error( $db ) ) {
		return $db;
	}
	if ( ! current_user_can( 'delete_post', $db->ID ) ) {
		return new WP_Error( 'wp_mem_db_forbidden', __( 'You do not have permission to delete this database.', 'wp-mem' ), array( 'status' => 403 ) );
	}

	wp_trash_post( $db->ID );
	return rest_ensure_response( array( 'deleted' => true, 'id' => (int) $db->ID ) );
}

/**
 * Validate a view configuration payload against schema (#49, #50, #52).
 *
 * @param array<string, mixed>             $params Input params.
 * @param array<int, array<string, mixed>> $schema Database schema.
 * @param array<string, mixed>|null        $existing Existing view for partial updates.
 * @return array<string, mixed>|WP_Error
 */
function wp_mem_databases_validate_view_payload( array $params, array $schema, mixed $existing = null ): array|WP_Error {
	$schema_map = wp_mem_databases_schema_map( $schema );
	$base       = is_array( $existing ) ? $existing : array(
		'id'            => 'view_' . wp_generate_password( 8, false, false ),
		'name'          => __( 'Untitled view', 'wp-mem' ),
		'layout'        => 'table',
		'visibility'    => 'shared',
		'ownerId'       => get_current_user_id(),
		'groupBy'       => '',
		'statusField'   => '',
		'dateField'     => '',
		'sort'          => array(),
		'filters'       => array(),
		'visibleFields' => array_keys( $schema_map ),
		'pageSize'      => 25,
	);

	if ( array_key_exists( 'name', $params ) ) {
		$name = sanitize_text_field( (string) $params['name'] );
		if ( '' === trim( $name ) ) {
			return new WP_Error( 'invalid_view_name', __( 'View name cannot be empty.', 'wp-mem' ), array( 'status' => 422 ) );
		}
		$base['name'] = $name;
	}

	if ( array_key_exists( 'layout', $params ) ) {
		$base['layout'] = wp_mem_databases_resolve_layout( (string) $params['layout'], $schema );
	}

	if ( array_key_exists( 'visibility', $params ) ) {
		$vis                = 'private' === (string) $params['visibility'] ? 'private' : 'shared';
		$base['visibility'] = $vis;
	}

	if ( array_key_exists( 'groupBy', $params ) ) {
		$group = sanitize_text_field( (string) $params['groupBy'] );
		if ( '' !== $group && ! isset( $schema_map[ $group ] ) ) {
			return new WP_Error( 'unknown_field', sprintf( __( 'Unknown group field "%s".', 'wp-mem' ), $group ), array( 'status' => 422 ) );
		}
		$base['groupBy'] = $group;
	}

	if ( array_key_exists( 'statusField', $params ) ) {
		$sf = sanitize_text_field( (string) $params['statusField'] );
		if ( '' !== $sf && ( ! isset( $schema_map[ $sf ] ) || 'status' !== $schema_map[ $sf ]['type'] ) ) {
			return new WP_Error( 'invalid_status_field', __( 'Board status field must be a status field.', 'wp-mem' ), array( 'status' => 422 ) );
		}
		$base['statusField'] = $sf;
	}

	if ( array_key_exists( 'dateField', $params ) ) {
		$df = sanitize_text_field( (string) $params['dateField'] );
		if ( '' !== $df && ( ! isset( $schema_map[ $df ] ) || 'date' !== $schema_map[ $df ]['type'] ) ) {
			return new WP_Error( 'invalid_date_field', __( 'Calendar date field must be a date field.', 'wp-mem' ), array( 'status' => 422 ) );
		}
		$base['dateField'] = $df;
	}

	if ( array_key_exists( 'visibleFields', $params ) ) {
		if ( ! is_array( $params['visibleFields'] ) ) {
			return new WP_Error( 'invalid_visible_fields', __( 'Visible fields must be a list.', 'wp-mem' ), array( 'status' => 422 ) );
		}
		$visible = array();
		foreach ( $params['visibleFields'] as $fid ) {
			$fid = (string) $fid;
			if ( ! isset( $schema_map[ $fid ] ) ) {
				return new WP_Error( 'unknown_field', sprintf( __( 'Unknown field "%s".', 'wp-mem' ), sanitize_text_field( $fid ) ), array( 'status' => 422 ) );
			}
			if ( ! in_array( $fid, $visible, true ) ) {
				$visible[] = $fid;
			}
		}
		$base['visibleFields'] = $visible;
	}

	if ( array_key_exists( 'filters', $params ) ) {
		$validated_filters = wp_mem_databases_validate_filters( $params['filters'], $schema );
		if ( is_wp_error( $validated_filters ) ) {
			return $validated_filters;
		}
		$base['filters'] = $validated_filters;
	}

	if ( array_key_exists( 'sort', $params ) ) {
		$validated_sort = wp_mem_databases_validate_sort( $params['sort'], $schema );
		if ( is_wp_error( $validated_sort ) ) {
			return $validated_sort;
		}
		$base['sort'] = $validated_sort;
	}

	if ( array_key_exists( 'pageSize', $params ) ) {
		$ps               = max( 1, min( 100, (int) $params['pageSize'] ) );
		$base['pageSize'] = $ps;
	}

	return $base;
}


function wp_mem_databases_rest_create_view( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$db_id = (int) wp_mem_databases_route_param( $request, 'id' );
	$db    = wp_mem_databases_load_db_or_error( $db_id, 'read' );
	if ( is_wp_error( $db ) ) {
		return $db;
	}

	$params     = $request->get_json_params();
	$params     = is_array( $params ) ? $params : $request->get_params();
	$visibility = 'private' === (string) ( $params['visibility'] ?? 'shared' ) ? 'private' : 'shared';

	if ( 'shared' === $visibility && ! wp_mem_databases_can_edit_post( $db ) ) {
		return new WP_Error( 'wp_mem_view_forbidden', __( 'Only editors may create shared views.', 'wp-mem' ), array( 'status' => 403 ) );
	}

	return wp_mem_databases_with_collection_lock(
		(int) $db->ID,
		'views',
		static function ( callable $verify_lock ) use ( $db_id, $params, $visibility ): mixed {
			$fresh_db = wp_mem_databases_load_db_or_error( $db_id, 'read' );
			if ( is_wp_error( $fresh_db ) ) {
				return $fresh_db;
			}
			if ( 'shared' === $visibility && ! wp_mem_databases_can_edit_post( $fresh_db ) ) {
				return new WP_Error( 'wp_mem_view_forbidden', __( 'Only editors may create shared views.', 'wp-mem' ), array( 'status' => 403 ) );
			}

			$schema = wp_mem_databases_get_schema( $fresh_db->ID );
			$view   = wp_mem_databases_validate_view_payload( $params, $schema, null );
			if ( is_wp_error( $view ) ) {
				return $view;
			}

			$views = wp_mem_databases_get_all_views( $fresh_db->ID, $schema );
			foreach ( $views as $existing_view ) {
				if ( (string) ( $existing_view['id'] ?? '' ) === (string) $view['id'] ) {
					$view['id'] = wp_mem_databases_unique_collection_id( 'view_', $views );
					break;
				}
			}
			$views[] = $view;

			$lock_ok = $verify_lock();
			if ( is_wp_error( $lock_ok ) ) {
				return $lock_ok;
			}

			update_post_meta( $fresh_db->ID, '_wp_mem_db_views', $views );

			$formatted_view = wp_mem_databases_format_view( $view, $fresh_db->ID, $schema );
			return new WP_REST_Response(
				array(
					'view'  => $formatted_view,
					'views' => wp_mem_databases_format_views( wp_mem_databases_visible_views_for_user( $views ), $fresh_db->ID, $schema ),
				),
				201
			);
		}
	);
}

/**
 * PATCH /databases/{id}/views/{viewId} — Update a single named view without altering others (#49, #52).
 */
function wp_mem_databases_rest_update_view( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$db_id = (int) wp_mem_databases_route_param( $request, 'id' );
	$db    = wp_mem_databases_load_db_or_error( $db_id, 'read' );
	if ( is_wp_error( $db ) ) {
		return $db;
	}

	$view_id = (string) wp_mem_databases_route_param( $request, 'viewId' );
	$params  = $request->get_json_params();
	$params  = is_array( $params ) ? $params : $request->get_params();

	// Reject definite permission failures before contending on the collection lock.
	$pre_schema = wp_mem_databases_get_schema( $db->ID );
	foreach ( wp_mem_databases_get_all_views( $db->ID, $pre_schema ) as $candidate ) {
		if ( (string) ( $candidate['id'] ?? '' ) === $view_id ) {
			$allowed = wp_mem_databases_can_mutate_view( $db, $candidate, $params, 'update' );
			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}
			break;
		}
	}

	return wp_mem_databases_with_collection_lock(
		(int) $db->ID,
		'views',
		static function ( callable $verify_lock ) use ( $db_id, $view_id, $params ): mixed {
			$fresh_db = wp_mem_databases_load_db_or_error( $db_id, 'read' );
			if ( is_wp_error( $fresh_db ) ) {
				return $fresh_db;
			}

			$schema = wp_mem_databases_get_schema( $fresh_db->ID );
			$views  = wp_mem_databases_get_all_views( $fresh_db->ID, $schema );
			$index  = -1;

			foreach ( $views as $i => $v ) {
				if ( (string) ( $v['id'] ?? '' ) === $view_id ) {
					$index = $i;
					break;
				}
			}

			if ( $index < 0 ) {
				return new WP_Error( 'wp_mem_view_not_found', __( 'View not found.', 'wp-mem' ), array( 'status' => 404 ) );
			}

			$existing = $views[ $index ];
			$allowed  = wp_mem_databases_can_mutate_view( $fresh_db, $existing, null, 'update' );
			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}

			$updated = wp_mem_databases_validate_view_payload( $params, $schema, $existing );
			if ( is_wp_error( $updated ) ) {
				return $updated;
			}

			$vis_allowed = wp_mem_databases_can_mutate_view( $fresh_db, $existing, array( 'visibility' => $updated['visibility'] ), 'update' );
			if ( is_wp_error( $vis_allowed ) ) {
				return $vis_allowed;
			}

			$views[ $index ] = $updated;
			if ( ! wp_mem_databases_shared_view_ids( $views ) ) {
				return new WP_Error( 'wp_mem_last_view', __( 'A database must retain at least one shared view.', 'wp-mem' ), array( 'status' => 422 ) );
			}

			$lock_ok = $verify_lock();
			if ( is_wp_error( $lock_ok ) ) {
				return $lock_ok;
			}

			$saved = wp_mem_databases_save_views( $fresh_db->ID, $views );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}

			$formatted_updated = wp_mem_databases_format_view( $updated, $fresh_db->ID, $schema );
			return rest_ensure_response(
				array(
					'view'  => $formatted_updated,
					'views' => wp_mem_databases_format_views( wp_mem_databases_visible_views_for_user( $views ), $fresh_db->ID, $schema ),
				)
			);
		}
	);
}


function wp_mem_databases_rest_delete_view( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$db_id = (int) wp_mem_databases_route_param( $request, 'id' );
	$db    = wp_mem_databases_load_db_or_error( $db_id, 'read' );
	if ( is_wp_error( $db ) ) {
		return $db;
	}

	$view_id = (string) wp_mem_databases_route_param( $request, 'viewId' );

	// Reject definite permission failures before contending on the collection lock.
	$pre_schema = wp_mem_databases_get_schema( $db->ID );
	foreach ( wp_mem_databases_get_all_views( $db->ID, $pre_schema ) as $candidate ) {
		if ( (string) ( $candidate['id'] ?? '' ) === $view_id ) {
			$allowed = wp_mem_databases_can_mutate_view( $db, $candidate, null, 'delete' );
			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}
			break;
		}
	}

	return wp_mem_databases_with_collection_lock(
		(int) $db->ID,
		'views',
		static function ( callable $verify_lock ) use ( $db_id, $view_id ): mixed {
			$fresh_db = wp_mem_databases_load_db_or_error( $db_id, 'read' );
			if ( is_wp_error( $fresh_db ) ) {
				return $fresh_db;
			}

			$schema = wp_mem_databases_get_schema( $fresh_db->ID );
			$views  = wp_mem_databases_get_all_views( $fresh_db->ID, $schema );
			$target = null;
			$next   = array();

			foreach ( $views as $v ) {
				if ( (string) ( $v['id'] ?? '' ) === $view_id ) {
					$target = $v;
				} else {
					$next[] = $v;
				}
			}

			if ( null === $target ) {
				return new WP_Error( 'wp_mem_view_not_found', __( 'View not found.', 'wp-mem' ), array( 'status' => 404 ) );
			}

			$allowed = wp_mem_databases_can_mutate_view( $fresh_db, $target, null, 'delete' );
			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}

			if ( ! wp_mem_databases_shared_view_ids( $next ) ) {
				return new WP_Error( 'wp_mem_last_view', __( 'A database must retain at least one shared view.', 'wp-mem' ), array( 'status' => 422 ) );
			}

			$lock_ok = $verify_lock();
			if ( is_wp_error( $lock_ok ) ) {
				return $lock_ok;
			}

			$saved = wp_mem_databases_save_views( $fresh_db->ID, $next );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}

			return rest_ensure_response(
				array(
					'deleted' => true,
					'views'   => wp_mem_databases_format_views( wp_mem_databases_visible_views_for_user( $next ), $fresh_db->ID, $schema ),
				)
			);
		}
	);
}


function wp_mem_databases_rest_create_preset( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$db_id = (int) wp_mem_databases_route_param( $request, 'id' );
	$db    = wp_mem_databases_load_db_or_error( $db_id, 'read' );
	if ( is_wp_error( $db ) ) {
		return $db;
	}

	$params     = $request->get_json_params();
	$params     = is_array( $params ) ? $params : $request->get_params();
	$visibility = 'private' === (string) ( $params['visibility'] ?? 'shared' ) ? 'private' : 'shared';

	if ( 'shared' === $visibility && ! wp_mem_databases_can_edit_post( $db ) ) {
		return new WP_Error( 'wp_mem_preset_forbidden', __( 'Only editors may create shared quick filters.', 'wp-mem' ), array( 'status' => 403 ) );
	}

	$name = sanitize_text_field( (string) ( $params['name'] ?? '' ) );
	if ( '' === trim( $name ) ) {
		return new WP_Error( 'invalid_preset', __( 'Preset name is required.', 'wp-mem' ), array( 'status' => 422 ) );
	}
	if ( mb_strlen( $name ) > 120 ) {
		return new WP_Error( 'invalid_preset', __( 'Preset name must be at most 120 characters.', 'wp-mem' ), array( 'status' => 422 ) );
	}

	return wp_mem_databases_with_collection_lock(
		(int) $db->ID,
		'presets',
		static function ( callable $verify_lock ) use ( $db_id, $params, $visibility, $name ): mixed {
			$fresh_db = wp_mem_databases_load_db_or_error( $db_id, 'read' );
			if ( is_wp_error( $fresh_db ) ) {
				return $fresh_db;
			}
			if ( 'shared' === $visibility && ! wp_mem_databases_can_edit_post( $fresh_db ) ) {
				return new WP_Error( 'wp_mem_preset_forbidden', __( 'Only editors may create shared quick filters.', 'wp-mem' ), array( 'status' => 403 ) );
			}

			$schema  = wp_mem_databases_get_schema( $fresh_db->ID );
			$filters = wp_mem_databases_validate_filters( $params['filters'] ?? array(), $schema );
			if ( is_wp_error( $filters ) ) {
				return $filters;
			}
			if ( empty( $filters ) ) {
				return new WP_Error( 'invalid_preset', __( 'Add at least one filter rule before saving a preset.', 'wp-mem' ), array( 'status' => 422 ) );
			}

			$all_presets   = wp_mem_databases_get_all_presets( $fresh_db->ID );
			$preset        = array(
				'id'         => wp_mem_databases_unique_collection_id( 'preset_', $all_presets ),
				'name'       => $name,
				'visibility' => $visibility,
				'ownerId'    => get_current_user_id(),
				'filters'    => $filters,
			);
			$all_presets[] = $preset;

			$lock_ok = $verify_lock();
			if ( is_wp_error( $lock_ok ) ) {
				return $lock_ok;
			}

			update_post_meta( $fresh_db->ID, '_wp_mem_db_presets', $all_presets );

			return new WP_REST_Response(
				array(
					'preset'  => wp_mem_databases_format_preset( $preset, $schema ),
					'presets' => wp_mem_databases_get_presets( $fresh_db->ID ),
				),
				201
			);
		}
	);
}


function wp_mem_databases_rest_update_preset( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$db_id = (int) wp_mem_databases_route_param( $request, 'id' );
	$db    = wp_mem_databases_load_db_or_error( $db_id, 'read' );
	if ( is_wp_error( $db ) ) {
		return $db;
	}

	$preset_id = (string) wp_mem_databases_route_param( $request, 'presetId' );
	$params    = $request->get_json_params();
	$params    = is_array( $params ) ? $params : $request->get_params();

	// Reject definite permission failures before contending on the collection lock.
	foreach ( wp_mem_databases_get_all_presets( $db->ID ) as $candidate ) {
		if ( (string) ( $candidate['id'] ?? '' ) === $preset_id ) {
			$allowed = wp_mem_databases_can_mutate_preset( $db, $candidate, $params, 'update' );
			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}
			break;
		}
	}

	return wp_mem_databases_with_collection_lock(
		(int) $db->ID,
		'presets',
		static function ( callable $verify_lock ) use ( $db_id, $preset_id, $params ): mixed {
			$fresh_db = wp_mem_databases_load_db_or_error( $db_id, 'read' );
			if ( is_wp_error( $fresh_db ) ) {
				return $fresh_db;
			}

			$all_presets = wp_mem_databases_get_all_presets( $fresh_db->ID );
			$index       = -1;

			foreach ( $all_presets as $i => $p ) {
				if ( is_array( $p ) && (string) ( $p['id'] ?? '' ) === $preset_id ) {
					$index = $i;
					break;
				}
			}

			if ( $index < 0 ) {
				return new WP_Error( 'wp_mem_preset_not_found', __( 'Quick filter preset not found.', 'wp-mem' ), array( 'status' => 404 ) );
			}

			$existing = $all_presets[ $index ];
			$allowed  = wp_mem_databases_can_mutate_preset( $fresh_db, $existing, null, 'update' );
			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}

			$schema  = wp_mem_databases_get_schema( $fresh_db->ID );
			$updated = wp_mem_databases_format_preset( $existing, $schema );
			$changed = false;

			if ( array_key_exists( 'name', $params ) ) {
				$name = sanitize_text_field( (string) $params['name'] );
				if ( '' === trim( $name ) ) {
					return new WP_Error( 'invalid_preset', __( 'Preset name is required.', 'wp-mem' ), array( 'status' => 422 ) );
				}
				if ( mb_strlen( $name ) > 120 ) {
					return new WP_Error( 'invalid_preset', __( 'Preset name must be at most 120 characters.', 'wp-mem' ), array( 'status' => 422 ) );
				}
				$updated['name'] = $name;
				$changed         = true;
			}

			if ( array_key_exists( 'visibility', $params ) ) {
				$vis = (string) $params['visibility'];
				if ( ! in_array( $vis, array( 'shared', 'private' ), true ) ) {
					return new WP_Error( 'invalid_visibility', __( 'Visibility must be shared or private.', 'wp-mem' ), array( 'status' => 422 ) );
				}
				$vis_allowed = wp_mem_databases_can_mutate_preset( $fresh_db, $existing, array( 'visibility' => $vis ), 'update' );
				if ( is_wp_error( $vis_allowed ) ) {
					return $vis_allowed;
				}
				$updated['visibility'] = $vis;
				$changed               = true;
			}

			if ( array_key_exists( 'filters', $params ) ) {
				$filters = wp_mem_databases_validate_filters( $params['filters'], $schema );
				if ( is_wp_error( $filters ) ) {
					return $filters;
				}
				if ( empty( $filters ) ) {
					return new WP_Error( 'invalid_preset', __( 'Add at least one filter rule before saving a preset.', 'wp-mem' ), array( 'status' => 422 ) );
				}
				$updated['filters'] = $filters;
				$changed            = true;
			}

			if ( ! $changed ) {
				return new WP_Error( 'empty_update', __( 'Provide a preset name, visibility or filter rules to update.', 'wp-mem' ), array( 'status' => 422 ) );
			}

			$all_presets[ $index ] = $updated;

			$lock_ok = $verify_lock();
			if ( is_wp_error( $lock_ok ) ) {
				return $lock_ok;
			}

			update_post_meta( $fresh_db->ID, '_wp_mem_db_presets', $all_presets );

			return rest_ensure_response(
				array(
					'preset'  => wp_mem_databases_format_preset( $updated, $schema ),
					'presets' => wp_mem_databases_get_presets( $fresh_db->ID ),
				)
			);
		}
	);
}


function wp_mem_databases_rest_delete_preset( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$db_id = (int) wp_mem_databases_route_param( $request, 'id' );
	$db    = wp_mem_databases_load_db_or_error( $db_id, 'read' );
	if ( is_wp_error( $db ) ) {
		return $db;
	}

	$preset_id = (string) wp_mem_databases_route_param( $request, 'presetId' );

	// Reject definite permission failures before contending on the collection lock.
	foreach ( wp_mem_databases_get_all_presets( $db->ID ) as $candidate ) {
		if ( (string) ( $candidate['id'] ?? '' ) === $preset_id ) {
			$allowed = wp_mem_databases_can_mutate_preset( $db, $candidate, null, 'delete' );
			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}
			break;
		}
	}

	return wp_mem_databases_with_collection_lock(
		(int) $db->ID,
		'presets',
		static function ( callable $verify_lock ) use ( $db_id, $preset_id ): mixed {
			$fresh_db = wp_mem_databases_load_db_or_error( $db_id, 'read' );
			if ( is_wp_error( $fresh_db ) ) {
				return $fresh_db;
			}

			$all_presets = wp_mem_databases_get_all_presets( $fresh_db->ID );
			$target      = null;
			$next        = array();

			foreach ( $all_presets as $p ) {
				if ( is_array( $p ) && (string) ( $p['id'] ?? '' ) === $preset_id ) {
					$target = $p;
				} else {
					$next[] = $p;
				}
			}

			if ( null === $target ) {
				return new WP_Error( 'wp_mem_preset_not_found', __( 'Quick filter preset not found.', 'wp-mem' ), array( 'status' => 404 ) );
			}

			$allowed = wp_mem_databases_can_mutate_preset( $fresh_db, $target, null, 'delete' );
			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}

			$lock_ok = $verify_lock();
			if ( is_wp_error( $lock_ok ) ) {
				return $lock_ok;
			}

			update_post_meta( $fresh_db->ID, '_wp_mem_db_presets', $next );

			return rest_ensure_response(
				array(
					'deleted' => true,
					'presets' => wp_mem_databases_get_presets( $fresh_db->ID ),
				)
			);
		}
	);
}


function wp_mem_databases_rest_list_templates( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$db = wp_mem_databases_load_db_or_error( (int) wp_mem_databases_route_param( $request, 'id' ), 'read' );
	if ( is_wp_error( $db ) ) {
		return $db;
	}

	$schema = wp_mem_databases_get_schema( $db->ID );
	return rest_ensure_response(
		array(
			'databaseId' => (int) $db->ID,
			'canEdit'    => wp_mem_databases_can_edit_post( $db ),
			'templates'  => wp_mem_databases_format_templates( $db->ID, wp_mem_databases_get_templates( $db->ID ), $schema ),
		)
	);
}


function wp_mem_databases_rest_create_template( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$db_id = (int) wp_mem_databases_route_param( $request, 'id' );
	$db    = wp_mem_databases_load_db_or_error( $db_id, 'edit' );
	if ( is_wp_error( $db ) ) {
		return $db;
	}

	$params = $request->get_json_params();
	$params = is_array( $params ) ? $params : $request->get_params();
	$name   = sanitize_text_field( (string) ( $params['name'] ?? '' ) );
	if ( '' === trim( $name ) ) {
		return new WP_Error( 'invalid_template', __( 'Template name is required.', 'wp-mem' ), array( 'status' => 422 ) );
	}

	return wp_mem_databases_with_collection_lock(
		(int) $db->ID,
		'templates',
		static function ( callable $verify_lock ) use ( $db_id, $params, $name ): mixed {
			$fresh_db = wp_mem_databases_load_db_or_error( $db_id, 'edit' );
			if ( is_wp_error( $fresh_db ) ) {
				return $fresh_db;
			}

			$schema   = wp_mem_databases_get_schema( $fresh_db->ID );
			$defaults = array();
			if ( ! empty( $params['fields'] ) && is_array( $params['fields'] ) ) {
				$checked = wp_mem_databases_validate_fields_payload( $params['fields'], $schema );
				if ( ! $checked['ok'] ) {
					return new WP_Error(
						'validation_failed',
						__( 'Template field defaults are invalid.', 'wp-mem' ),
						array(
							'status' => 422,
							'errors' => $checked['errors'],
						)
					);
				}
				$defaults = $checked['values'];
			}

			$content     = wp_kses_post( (string) ( $params['content'] ?? '' ) );
			$templates   = wp_mem_databases_get_templates( $fresh_db->ID );
			$tpl         = array(
				'id'          => wp_mem_databases_unique_collection_id( 'tpl_', $templates ),
				'dbId'        => (int) $fresh_db->ID,
				'name'        => $name,
				'description' => sanitize_text_field( (string) ( $params['description'] ?? '' ) ),
				'fields'      => $defaults,
				'content'     => $content,
			);
			$templates[] = $tpl;

			$lock_ok = $verify_lock();
			if ( is_wp_error( $lock_ok ) ) {
				return $lock_ok;
			}

			update_post_meta( $fresh_db->ID, '_wp_mem_db_templates', $templates );

			return new WP_REST_Response(
				array(
					'template'  => wp_mem_databases_format_template( $tpl, $fresh_db->ID, $schema ),
					'templates' => wp_mem_databases_format_templates( $fresh_db->ID, $templates, $schema ),
				),
				201
			);
		}
	);
}


function wp_mem_databases_rest_update_template( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$db_id = (int) wp_mem_databases_route_param( $request, 'id' );
	$db    = wp_mem_databases_load_db_or_error( $db_id, 'edit' );
	if ( is_wp_error( $db ) ) {
		return $db;
	}

	$tpl_id = (string) wp_mem_databases_route_param( $request, 'templateId' );
	$params = $request->get_json_params();
	$params = is_array( $params ) ? $params : $request->get_params();

	if ( ! array_key_exists( 'name', $params )
		&& ! array_key_exists( 'description', $params )
		&& ! array_key_exists( 'fields', $params )
		&& ! array_key_exists( 'content', $params ) ) {
		return new WP_Error(
			'empty_update',
			__( 'Provide at least one of name, description, fields or content to update.', 'wp-mem' ),
			array( 'status' => 422 )
		);
	}

	return wp_mem_databases_with_collection_lock(
		(int) $db->ID,
		'templates',
		static function ( callable $verify_lock ) use ( $db_id, $tpl_id, $params ): mixed {
			$fresh_db = wp_mem_databases_load_db_or_error( $db_id, 'edit' );
			if ( is_wp_error( $fresh_db ) ) {
				return $fresh_db;
			}

			$templates = wp_mem_databases_get_templates( $fresh_db->ID );
			$index     = -1;

			foreach ( $templates as $i => $item ) {
				if ( is_array( $item ) && (string) ( $item['id'] ?? '' ) === $tpl_id ) {
					$index = $i;
					break;
				}
			}

			if ( $index < 0 ) {
				return new WP_Error( 'wp_mem_template_not_found', __( 'Template not found.', 'wp-mem' ), array( 'status' => 404 ) );
			}

			$existing = $templates[ $index ];
			$updated  = $existing;
			$schema   = wp_mem_databases_get_schema( $fresh_db->ID );

			if ( array_key_exists( 'name', $params ) ) {
				$name = sanitize_text_field( (string) $params['name'] );
				if ( '' === trim( $name ) ) {
					return new WP_Error( 'invalid_template', __( 'Template name is required.', 'wp-mem' ), array( 'status' => 422 ) );
				}
				$updated['name'] = $name;
			}

			if ( array_key_exists( 'description', $params ) ) {
				$updated['description'] = sanitize_text_field( (string) $params['description'] );
			}

			if ( array_key_exists( 'content', $params ) ) {
				$updated['content'] = wp_kses_post( (string) $params['content'] );
			}

			// Reconcile existing stored defaults against current schema without dropping hidden relation targets.
			$existing_reconciled = wp_mem_databases_reconcile_template_fields( $existing['fields'] ?? array(), $schema, false );

			if ( array_key_exists( 'fields', $params ) ) {
				if ( ! is_array( $params['fields'] ) ) {
					return new WP_Error(
						'validation_failed',
						__( 'Template field defaults are invalid.', 'wp-mem' ),
						array(
							'status' => 422,
							'errors' => array( '_fields' => __( 'Fields must be an associative map.', 'wp-mem' ) ),
						)
					);
				}
				$checked = wp_mem_databases_validate_fields_payload( $params['fields'], $schema );
				if ( ! $checked['ok'] ) {
					return new WP_Error(
						'validation_failed',
						__( 'Template field defaults are invalid.', 'wp-mem' ),
						array(
							'status' => 422,
							'errors' => $checked['errors'],
						)
					);
				}
				$next_defaults = $checked['values'];
				foreach ( $schema as $def ) {
					if ( 'relation' !== ( $def['type'] ?? '' ) ) {
						continue;
					}
					$fid       = $def['id'];
					$target_db = (int) ( $def['targetDb'] ?? 0 );
					$prior_ids = is_array( $existing_reconciled[ $fid ] ?? null ) ? $existing_reconciled[ $fid ] : array();
					if ( array_key_exists( $fid, $next_defaults ) ) {
						$next_defaults[ $fid ] = wp_mem_databases_merge_relation_ids( $prior_ids, $next_defaults[ $fid ], $target_db );
					} elseif ( ! empty( $prior_ids ) ) {
						$preserved = wp_mem_databases_merge_relation_ids( $prior_ids, array(), $target_db );
						if ( ! empty( $preserved ) ) {
							$next_defaults[ $fid ] = $preserved;
						}
					}
				}
				$updated['fields'] = $next_defaults;
			} else {
				$updated['fields'] = $existing_reconciled;
			}

			$updated['dbId']     = (int) $fresh_db->ID;
			$templates[ $index ] = $updated;

			$lock_ok = $verify_lock();
			if ( is_wp_error( $lock_ok ) ) {
				return $lock_ok;
			}

			update_post_meta( $fresh_db->ID, '_wp_mem_db_templates', $templates );

			return rest_ensure_response(
				array(
					'template'  => wp_mem_databases_format_template( $updated, $fresh_db->ID, $schema ),
					'templates' => wp_mem_databases_format_templates( $fresh_db->ID, $templates, $schema ),
				)
			);
		}
	);
}


function wp_mem_databases_rest_delete_template( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$db_id = (int) wp_mem_databases_route_param( $request, 'id' );
	$db    = wp_mem_databases_load_db_or_error( $db_id, 'edit' );
	if ( is_wp_error( $db ) ) {
		return $db;
	}

	$tpl_id = (string) wp_mem_databases_route_param( $request, 'templateId' );

	return wp_mem_databases_with_collection_lock(
		(int) $db->ID,
		'templates',
		static function ( callable $verify_lock ) use ( $db_id, $tpl_id ): mixed {
			$fresh_db = wp_mem_databases_load_db_or_error( $db_id, 'edit' );
			if ( is_wp_error( $fresh_db ) ) {
				return $fresh_db;
			}

			$templates = array_values(
				array_filter(
					wp_mem_databases_get_templates( $fresh_db->ID ),
					static function ( mixed $t ) use ( $tpl_id ): mixed {
						return (string) ( $t['id'] ?? '' ) !== $tpl_id;
					}
				)
			);

			$lock_ok = $verify_lock();
			if ( is_wp_error( $lock_ok ) ) {
				return $lock_ok;
			}

			update_post_meta( $fresh_db->ID, '_wp_mem_db_templates', $templates );

			$schema = wp_mem_databases_get_schema( $fresh_db->ID );
			return rest_ensure_response(
				array(
					'templates' => wp_mem_databases_format_templates( $fresh_db->ID, $templates, $schema ),
				)
			);
		}
	);
}


function wp_mem_databases_rest_create_record( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$db = wp_mem_databases_load_db_or_error( (int) wp_mem_databases_route_param( $request, 'id' ), 'read' );
	if ( is_wp_error( $db ) ) {
		return $db;
	}
	if ( ! wp_mem_databases_can_create_record( $db ) ) {
		return new WP_Error( 'wp_mem_record_forbidden', __( 'You do not have permission to add records to this database.', 'wp-mem' ), array( 'status' => 403 ) );
	}

	$params = $request->get_json_params();
	$params = is_array( $params ) ? $params : $request->get_params();
	$title  = wp_mem_databases_sanitize_text_value( (string) ( $params['title'] ?? '' ), true );
	if ( '' === trim( $title ) ) {
		return new WP_Error( 'invalid_title', __( 'Record title is required.', 'wp-mem' ), array( 'status' => 422 ) );
	}

	$schema         = wp_mem_databases_get_schema( $db->ID );
	$title_field_id = wp_mem_databases_resolve_title_field_id( $db->ID, $schema );

	// Start with schema defaults (enforcing object-level read access on any relation defaults).
	$merged_fields = array();
	foreach ( $schema as $def ) {
		if ( array_key_exists( 'default', $def ) && null !== $def['default'] ) {
			if ( 'relation' === ( $def['type'] ?? '' ) ) {
				$merged_fields[ $def['id'] ] = wp_mem_databases_filter_readable_relation_ids(
					$def['default'],
					(int) ( $def['targetDb'] ?? 0 )
				);
			} else {
				$merged_fields[ $def['id'] ] = $def['default'];
			}
		}
	}

	$content     = '';
	$template_id = sanitize_text_field( (string) ( $params['templateId'] ?? '' ) );
	if ( '' !== $template_id ) {
		$matched_tpl = null;
		foreach ( wp_mem_databases_get_templates( $db->ID ) as $tpl ) {
			if ( (string) ( $tpl['id'] ?? '' ) === $template_id ) {
				$matched_tpl = $tpl;
				break;
			}
		}
		if ( null === $matched_tpl ) {
			return new WP_Error(
				'template_mismatch',
				__( 'Selected template does not belong to this database.', 'wp-mem' ),
				array( 'status' => 422 )
			);
		}
		// Reconcile template defaults against current schema and caller object-level access (#56).
		if ( is_array( $matched_tpl['fields'] ?? null ) ) {
			$reconciled_tpl_fields = wp_mem_databases_reconcile_template_fields( $matched_tpl['fields'], $schema, true );
			$merged_fields         = array_merge( $merged_fields, $reconciled_tpl_fields );
		}
		$content = (string) ( $matched_tpl['content'] ?? '' );
	}

	if ( array_key_exists( 'content', $params ) && '' !== (string) $params['content'] ) {
		$content = wp_kses_post( (string) $params['content'] );
	}

	if ( array_key_exists( 'fields', $params ) && ! empty( $params['fields'] ) ) {
		$checked_explicit = wp_mem_databases_validate_fields_payload( $params['fields'], $schema );
		if ( ! $checked_explicit['ok'] ) {
			return new WP_Error(
				'validation_failed',
				__( 'One or more field values are invalid.', 'wp-mem' ),
				array(
					'status' => 422,
					'errors' => $checked_explicit['errors'],
				)
			);
		}
		$merged_fields = array_merge( $merged_fields, $checked_explicit['values'] );
	}

	// Keep typed title source column aligned when omitted on creation.
	if ( '' !== $title_field_id && ! array_key_exists( $title_field_id, $merged_fields ) ) {
		$schema_map = wp_mem_databases_schema_map( $schema );
		$probe      = isset( $schema_map[ $title_field_id ] )
			? wp_mem_databases_validate_field_value( $schema_map[ $title_field_id ], $title )
			: array( 'ok' => false );
		if ( ! empty( $probe['ok'] ) ) {
			$merged_fields[ $title_field_id ] = $probe['value'];
		}
	}

	foreach ( $schema as $def ) {
		if ( ! empty( $def['required'] ) && ! array_key_exists( $def['id'], $merged_fields ) ) {
			$merged_fields[ $def['id'] ] = '';
		}
	}

	// Validate ALL fields before inserting page so failed validation never leaves an orphan!
	$checked = wp_mem_databases_validate_fields_payload( $merged_fields, $schema );
	if ( ! $checked['ok'] ) {
		return new WP_Error(
			'validation_failed',
			__( 'One or more field values are invalid.', 'wp-mem' ),
			array(
				'status' => 422,
				'errors' => $checked['errors'],
			)
		);
	}

	// Pre-check reciprocal relation permissions before creating page.
	$recip_check = wp_mem_databases_check_reciprocal_permissions( array(), $checked['values'], $schema );
	if ( is_wp_error( $recip_check ) ) {
		return $recip_check;
	}

	$user_id = get_current_user_id();
	$page_id = wp_mem_databases_save_record_post(
		array(
			'post_type'    => 'wp_mem_record',
			'post_title'   => $title,
			'post_content' => $content,
			'post_status'  => wp_mem_databases_creation_status( $request->get_param( 'visibility' ) ),
			'post_author'  => $user_id,
		),
		false
	);

	if ( is_wp_error( $page_id ) ) {
		return $page_id;
	}

	$db_meta_ok     = wp_mem_databases_write_post_meta( $page_id, '_wp_mem_db', (int) $db->ID, false );
	$fields_meta_ok = wp_mem_databases_write_post_meta( $page_id, '_wp_mem_fields', $checked['values'], true );
	$rev_meta_ok    = wp_mem_databases_write_post_meta( $page_id, '_wp_mem_record_rev', 1, false );
	if ( ! $db_meta_ok || ! $fields_meta_ok || ! $rev_meta_ok ) {
		wp_delete_post( $page_id, true );
		return new WP_Error(
			'wp_mem_record_save_failed',
			__( 'Could not save record metadata.', 'wp-mem' ),
			array( 'status' => 500 )
		);
	}
	update_post_meta( $page_id, '_wp_mem_last_editor', $user_id );
	update_post_meta( $page_id, '_wp_mem_modified_at', current_time( 'mysql', true ) );

	$applied_targets = array();
	$recip           = wp_mem_databases_sync_reciprocal_relations( $page_id, array(), $checked['values'], $schema, true, $applied_targets );
	if ( is_wp_error( $recip ) ) {
		wp_delete_post( $page_id, true );
		wp_mem_databases_rollback_reciprocal_targets( $applied_targets, $page_id, false );
		return $recip;
	}

	if ( function_exists( 'clean_post_cache' ) ) {
		clean_post_cache( $page_id );
	}
	$post = get_post( $page_id );
	return new WP_REST_Response(
		array(
			'ok'     => true,
			'record' => wp_mem_databases_format_record( $post, $db->ID, $schema, true ),
		),
		201
	);
}

/**
 * Pre-flight permission check for reciprocal relation targets.
 *
 * @param array<string, mixed>             $old_fields Previous fields.
 * @param array<string, mixed>             $new_fields Next fields.
 * @param array<int, array<string, mixed>> $schema     Schema.
 * @return true|WP_Error
 */
function wp_mem_databases_check_reciprocal_permissions( array $old_fields, array $new_fields, array $schema ): bool|WP_Error {
	foreach ( $schema as $field ) {
		if ( 'relation' !== ( $field['type'] ?? '' ) || empty( $field['reciprocalFieldId'] ) ) {
			continue;
		}
		$target_db     = (int) ( $field['targetDb'] ?? 0 );
		$reciprocal_id = (string) $field['reciprocalFieldId'];
		if ( $target_db <= 0 ) {
			continue;
		}
		$target_schema = wp_mem_databases_schema_map( wp_mem_databases_get_schema( $target_db ) );
		if ( ! isset( $target_schema[ $reciprocal_id ] ) || 'relation' !== ( $target_schema[ $reciprocal_id ]['type'] ?? '' ) ) {
			continue;
		}
		$fid     = $field['id'];
		$old_ids = is_array( $old_fields[ $fid ] ?? null ) ? array_map( 'intval', $old_fields[ $fid ] ) : array();
		$new_ids = is_array( $new_fields[ $fid ] ?? null ) ? array_map( 'intval', $new_fields[ $fid ] ) : array();
		$changed = array_unique( array_merge( array_diff( $new_ids, $old_ids ), array_diff( $old_ids, $new_ids ) ) );
		foreach ( $changed as $tid ) {
			$tpost = get_post( (int) $tid );
			if ( $tpost instanceof WP_Post && ! wp_mem_databases_can_edit_post( $tpost ) ) {
				return new WP_Error(
					'wp_mem_reciprocal_forbidden',
					__( 'You do not have permission to update a related record.', 'wp-mem' ),
					array( 'status' => 403 )
				);
			}
		}
	}
	return true;
}


function wp_mem_databases_rest_get_record( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$db = wp_mem_databases_load_db_or_error( (int) wp_mem_databases_route_param( $request, 'id' ), 'read' );
	if ( is_wp_error( $db ) ) {
		return $db;
	}

	$record_id = (int) wp_mem_databases_route_param( $request, 'recordId' );
	$post      = get_post( $record_id );
	if ( ! ( $post instanceof WP_Post ) || ! in_array( $post->post_type, array( 'page', 'wp_mem_record' ), true ) || (int) get_post_meta( $record_id, '_wp_mem_db', true ) !== (int) $db->ID ) {
		return new WP_Error( 'wp_mem_record_not_found', __( 'Record not found in this database.', 'wp-mem' ), array( 'status' => 404 ) );
	}
	if ( ! wp_mem_permissions_can_read_document( $post, 0, WP_Mem_Document_Read_Policy::LoginEditOnlyPageOrRecord ) ) {
		return new WP_Error( 'wp_mem_record_forbidden', __( 'You do not have access to this record.', 'wp-mem' ), array( 'status' => 403 ) );
	}

	$schema = wp_mem_databases_get_schema( $db->ID );
	return rest_ensure_response(
		array(
			'record'   => wp_mem_databases_format_record( $post, $db->ID, $schema, true ),
			'database' => wp_mem_databases_format_database( $db, false ),
			'people'   => wp_mem_databases_list_people(),
		)
	);
}


function wp_mem_databases_rest_update_record( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$db = wp_mem_databases_load_db_or_error( (int) wp_mem_databases_route_param( $request, 'id' ), 'read' );
	if ( is_wp_error( $db ) ) {
		return $db;
	}

	$record_id = (int) wp_mem_databases_route_param( $request, 'recordId' );
	$post      = get_post( $record_id );
	if ( ! ( $post instanceof WP_Post ) || ! in_array( $post->post_type, array( 'page', 'wp_mem_record' ), true ) || (int) get_post_meta( $record_id, '_wp_mem_db', true ) !== (int) $db->ID ) {
		return new WP_Error( 'wp_mem_record_not_found', __( 'Record not found in this database.', 'wp-mem' ), array( 'status' => 404 ) );
	}

	$schema = wp_mem_databases_get_schema( $db->ID );

	if ( ! wp_mem_databases_can_edit_post( $post ) ) {
		return new WP_Error(
			'wp_mem_record_forbidden',
			__( 'You do not have permission to edit this record.', 'wp-mem' ),
			array(
				'status' => 403,
			)
		);
	}

	$params = $request->get_json_params();
	$params = is_array( $params ) ? $params : $request->get_params();
	// Require a valid positive integer revision at the REST boundary.
	$expected_revision = wp_mem_databases_require_version_token(
		$params,
		'revision',
		'revision_required',
		__( 'Provide the current revision when updating a record.', 'wp-mem' ),
		'invalid_revision',
		__( 'revision must be a positive integer.', 'wp-mem' )
	);
	if ( is_wp_error( $expected_revision ) ) {
		return $expected_revision;
	}

	$prior_record = wp_mem_databases_format_record( $post, $db->ID, $schema, false );

	$build_revision_conflict = static function () use ( $record_id, $db, $schema, $prior_record ): mixed {
		if ( function_exists( 'clean_post_cache' ) ) {
			clean_post_cache( $record_id );
		}
		$latest_post   = get_post( $record_id );
		$latest_record = $latest_post instanceof WP_Post
			? wp_mem_databases_format_record( $latest_post, $db->ID, $schema, false )
			: $prior_record;
		return new WP_Error(
			'wp_mem_revision_conflict',
			__( 'This record was updated by someone else. Refreshing latest values.', 'wp-mem' ),
			array(
				'status' => 409,
				'record' => $latest_record,
			)
		);
	};

	// Check the validated client revision now and claim the same revision under the lock.
	$current_rev = function_exists( 'wp_mem_record_get_revision' )
		? wp_mem_record_get_revision( $record_id, true )
		: (int) $prior_record['revision'];
	if ( $expected_revision !== $current_rev ) {
		return $build_revision_conflict();
	}

	$had_old_fields_meta = function_exists( 'metadata_exists' ) ? metadata_exists( 'post', $record_id, '_wp_mem_fields' ) : false;
	$old_fields_raw      = get_post_meta( $record_id, '_wp_mem_fields', true );
	$old_fields          = is_array( $old_fields_raw ) ? $old_fields_raw : array();
	$next_fields         = $old_fields;

	$schema_map = wp_mem_databases_schema_map( $schema );
	if ( array_key_exists( 'fields', $params ) ) {
		$checked = wp_mem_databases_validate_fields_payload( $params['fields'], $schema );
		if ( ! $checked['ok'] ) {
			return new WP_Error(
				'validation_failed',
				__( 'Invalid field value.', 'wp-mem' ),
				array(
					'status' => 422,
					'errors' => $checked['errors'],
					'record' => $prior_record,
				)
			);
		}
		foreach ( $checked['values'] as $k => $v ) {
			if ( isset( $schema_map[ $k ] ) && 'relation' === ( $schema_map[ $k ]['type'] ?? '' ) ) {
				$prior_val         = array_key_exists( $k, $old_fields ) ? $old_fields[ $k ] : ( $schema_map[ $k ]['default'] ?? array() );
				$next_fields[ $k ] = wp_mem_databases_merge_relation_ids(
					$prior_val,
					$v,
					(int) ( $schema_map[ $k ]['targetDb'] ?? 0 )
				);
			} else {
				$next_fields[ $k ] = $v;
			}
		}
	}

	$post_update    = array( 'ID' => $record_id );
	$needs_post     = false;
	$title_field_id = wp_mem_databases_resolve_title_field_id( $db->ID, $schema );

	$title_changed = false;
	if ( array_key_exists( 'title', $params ) ) {
		$title = wp_mem_databases_sanitize_text_value( (string) $params['title'], true );
		if ( '' === trim( $title ) ) {
			return new WP_Error(
				'invalid_title',
				__( 'Record title cannot be empty.', 'wp-mem' ),
				array(
					'status' => 422,
					'errors' => array( 'title' => __( 'Title cannot be empty.', 'wp-mem' ) ),
					'record' => $prior_record,
				)
			);
		}
		$title_changed             = ( $title !== (string) $post->post_title );
		$post_update['post_title'] = $title;
		$needs_post                = true;
		if ( '' !== $title_field_id && $title_changed && ( ! array_key_exists( 'fields', $params ) || ! is_array( $params['fields'] ) || ! array_key_exists( $title_field_id, $params['fields'] ) ) ) {
			$schema_map = wp_mem_databases_schema_map( $schema );
			$probe      = isset( $schema_map[ $title_field_id ] )
				? wp_mem_databases_validate_field_value( $schema_map[ $title_field_id ], $title )
				: array( 'ok' => false );
			if ( ! empty( $probe['ok'] ) ) {
				$next_fields[ $title_field_id ] = $probe['value'];
			}
		}
	}
	if ( ! $title_changed && '' !== $title_field_id && array_key_exists( 'fields', $params ) && is_array( $params['fields'] ) && array_key_exists( $title_field_id, $params['fields'] ) ) {
		$synced = $next_fields[ $title_field_id ] ?? null;
		if ( is_bool( $synced ) ) {
			$synced_title = $synced ? 'true' : 'false';
		} elseif ( null !== $synced && '' !== (string) $synced ) {
			$synced_title = wp_mem_databases_sanitize_text_value( (string) $synced, true );
		} else {
			$synced_title = '';
		}
		if ( '' !== trim( $synced_title ) ) {
			$post_update['post_title'] = $synced_title;
			$needs_post                = true;
		}
	}

	if ( array_key_exists( 'content', $params ) ) {
		$post_update['post_content'] = wp_kses_post( (string) $params['content'] );
		$needs_post                  = true;
	}

	// Pre-check reciprocal relation permissions before claiming revision or writing anything.
	$recip_check = wp_mem_databases_check_reciprocal_permissions( $old_fields, $next_fields, $schema );
	if ( is_wp_error( $recip_check ) ) {
		return $recip_check;
	}

	$had_title_is_empty = function_exists( 'metadata_exists' ) ? metadata_exists( 'post', $record_id, '_wp_mem_title_is_empty' ) : false;
	$old_title_is_empty = $had_title_is_empty ? get_post_meta( $record_id, '_wp_mem_title_is_empty', true ) : null;
	$had_last_editor    = function_exists( 'metadata_exists' ) ? metadata_exists( 'post', $record_id, '_wp_mem_last_editor' ) : false;
	$old_last_editor    = $had_last_editor ? get_post_meta( $record_id, '_wp_mem_last_editor', true ) : null;
	$had_modified_at    = function_exists( 'metadata_exists' ) ? metadata_exists( 'post', $record_id, '_wp_mem_modified_at' ) : false;
	$old_modified_at    = $had_modified_at ? get_post_meta( $record_id, '_wp_mem_modified_at', true ) : null;
	$old_post_snapshot  = array(
		'ID'            => $record_id,
		'post_title'    => $post->post_title,
		'post_content'  => $post->post_content,
		'post_author'   => (int) $post->post_author,
		'post_date'     => $post->post_date,
		'post_date_gmt' => $post->post_date_gmt,
	);

	// Atomically lock source record, claim next revision via CAS, and persist source
	// post + fields before syncing reciprocal targets.
	$source_lock = function_exists( 'wp_mem_record_lock' ) ? wp_mem_record_lock( $record_id ) : array( 'local' => true );
	if ( false === $source_lock ) {
		return $build_revision_conflict();
	}

	$post_written        = false;
	$title_empty_deleted = false;
	$next_revision       = $expected_revision + 1;
	$source_write_error  = null;

	try {
		$claimed = wp_mem_record_compare_and_swap_revision( $record_id, $expected_revision, $next_revision );
		if ( ! $claimed ) {
			$source_write_error = $build_revision_conflict();
		}

		if ( null === $source_write_error && $needs_post ) {
			// Preserve original post_author and post_date (#41, #48).
			$post_update['post_author']   = (int) $post->post_author;
			$post_update['post_date']     = $post->post_date;
			$post_update['post_date_gmt'] = $post->post_date_gmt;
			if ( function_exists( 'wp_mem_record_saved_hook_suppressed' ) ) {
				wp_mem_record_saved_hook_suppressed( $record_id, true );
			}
			try {
				$updated = wp_mem_databases_save_record_post( $post_update, true );
			} finally {
				if ( function_exists( 'wp_mem_record_saved_hook_suppressed' ) ) {
					wp_mem_record_saved_hook_suppressed( $record_id, false );
				}
			}
			if ( is_wp_error( $updated ) ) {
				// Never decrement _wp_mem_record_rev on early exit; leave revision monotonic.
				if ( function_exists( 'clean_post_cache' ) ) {
					clean_post_cache( $record_id );
				}
				$source_write_error = $updated;
			} else {
				$post_written = true;
				if ( isset( $post_update['post_title'] ) && '' !== trim( (string) $post_update['post_title'] ) && $had_title_is_empty ) {
					delete_post_meta( $record_id, '_wp_mem_title_is_empty' );
					$title_empty_deleted = true;
				}
			}
		}

		if ( null === $source_write_error ) {
			if ( ! wp_mem_databases_write_post_meta( $record_id, '_wp_mem_fields', $next_fields, true ) ) {
				// Advance revision monotonically via CAS before restoring any post mutations.
				if ( $post_written ) {
					$can_restore = wp_mem_record_compare_and_swap_revision( $record_id, $next_revision, $next_revision + 1 );
					if ( $can_restore ) {
						if ( $title_empty_deleted ) {
							wp_mem_databases_restore_post_meta( $record_id, '_wp_mem_title_is_empty', $had_title_is_empty, $old_title_is_empty, false );
						}
						if ( function_exists( 'wp_mem_record_saved_hook_suppressed' ) ) {
							wp_mem_record_saved_hook_suppressed( $record_id, true );
						}
						try {
							wp_mem_databases_save_record_post( $old_post_snapshot, true );
						} finally {
							if ( function_exists( 'wp_mem_record_saved_hook_suppressed' ) ) {
								wp_mem_record_saved_hook_suppressed( $record_id, false );
							}
						}
					}
				}
				if ( function_exists( 'clean_post_cache' ) ) {
					clean_post_cache( $record_id );
				}
				$source_write_error = new WP_Error(
					'wp_mem_record_save_failed',
					__( 'Could not save record fields.', 'wp-mem' ),
					array( 'status' => 500 )
				);
			} else {
				update_post_meta( $record_id, '_wp_mem_last_editor', get_current_user_id() );
				update_post_meta( $record_id, '_wp_mem_modified_at', current_time( 'mysql', true ) );
			}
		}
	} finally {
		if ( empty( $source_lock['local'] ) && function_exists( 'wp_mem_record_unlock' ) ) {
			wp_mem_record_unlock( $source_lock );
		}
	}

	if ( null !== $source_write_error ) {
		return $source_write_error;
	}

	// Conditional full source snapshot rollback when reciprocal sync fails: advances revision
	// monotonically via CAS under the source lock so a newer committed edit is never overwritten.
	$rollback_source_snapshot = static function () use (
		$record_id,
		$post_written,
		$title_empty_deleted,
		$old_post_snapshot,
		$had_old_fields_meta,
		$old_fields_raw,
		$had_title_is_empty,
		$old_title_is_empty,
		$had_last_editor,
		$old_last_editor,
		$had_modified_at,
		$old_modified_at,
		$next_revision
	): mixed {
		$reverted = false;
		$lock     = function_exists( 'wp_mem_record_lock' ) ? wp_mem_record_lock( $record_id ) : array( 'local' => true );
		if ( false !== $lock ) {
			try {
				$reverted = wp_mem_record_compare_and_swap_revision( $record_id, $next_revision, $next_revision + 1 );
				if ( $reverted ) {
					wp_mem_databases_restore_post_meta( $record_id, '_wp_mem_fields', $had_old_fields_meta, $old_fields_raw, true );
					wp_mem_databases_restore_post_meta( $record_id, '_wp_mem_last_editor', $had_last_editor, $old_last_editor, false );
					wp_mem_databases_restore_post_meta( $record_id, '_wp_mem_modified_at', $had_modified_at, $old_modified_at, false );
					if ( $title_empty_deleted ) {
						wp_mem_databases_restore_post_meta( $record_id, '_wp_mem_title_is_empty', $had_title_is_empty, $old_title_is_empty, false );
					}
					if ( $post_written ) {
						if ( function_exists( 'wp_mem_record_saved_hook_suppressed' ) ) {
							wp_mem_record_saved_hook_suppressed( $record_id, true );
						}
						try {
							wp_mem_databases_save_record_post( $old_post_snapshot, true );
						} finally {
							if ( function_exists( 'wp_mem_record_saved_hook_suppressed' ) ) {
								wp_mem_record_saved_hook_suppressed( $record_id, false );
							}
						}
					}
					if ( function_exists( 'clean_post_cache' ) ) {
						clean_post_cache( $record_id );
					}
				}
			} finally {
				if ( empty( $lock['local'] ) && function_exists( 'wp_mem_record_unlock' ) ) {
					wp_mem_record_unlock( $lock );
				}
			}
		}

		return $reverted;
	};

	$applied_targets = array();
	$recip           = wp_mem_databases_sync_reciprocal_relations( $record_id, $old_fields, $next_fields, $schema, true, $applied_targets );
	if ( is_wp_error( $recip ) ) {
		$source_reverted = $rollback_source_snapshot();
		if ( $source_reverted ) {
			wp_mem_databases_rollback_reciprocal_targets( $applied_targets, $record_id, true, false );
		} else {
			// A concurrent edit already committed on the source: roll back already-synced targets
			// first, then reconcile the source's own reciprocal links against live target state so
			// both directions remain symmetric without erasing unrelated newer edits.
			wp_mem_databases_rollback_reciprocal_targets( $applied_targets, $record_id, true, true );
			wp_mem_databases_repair_source_reciprocal_links( $record_id, $old_fields, $next_fields, $schema );
		}
		return $recip;
	}

	if ( function_exists( 'clean_post_cache' ) ) {
		clean_post_cache( $record_id );
	}

	$fresh = get_post( $record_id );
	return rest_ensure_response(
		array(
			'ok'     => true,
			'record' => wp_mem_databases_format_record( $fresh, $db->ID, $schema, array_key_exists( 'content', $params ) ),
		)
	);
}


function wp_mem_databases_rest_relation_options( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$db = wp_mem_databases_load_db_or_error( (int) wp_mem_databases_route_param( $request, 'id' ), 'read' );
	if ( is_wp_error( $db ) ) {
		return $db;
	}

	$search  = strtolower( trim( (string) $request->get_param( 'search' ) ) );
	$posts   = wp_mem_databases_query_accessible_record_posts( $db->ID );
	$options = array();

	foreach ( $posts as $post ) {
		$title = '' !== $post->post_title ? $post->post_title : __( 'Untitled', 'wp-mem' );
		if ( '' !== $search && false === strpos( strtolower( $title ), $search ) ) {
			continue;
		}
		$options[] = array(
			'id'    => (int) $post->ID,
			'title' => $title,
		);
	}

	return rest_ensure_response( array( 'options' => $options ) );
}


function wp_mem_databases_rest_record_context( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$record_id = (int) wp_mem_databases_route_param( $request, 'recordId' );
	$post      = get_post( $record_id );
	if ( ! ( $post instanceof WP_Post ) || ! in_array( $post->post_type, array( 'page', 'wp_mem_record' ), true ) || ! wp_mem_permissions_can_read_document( $post, 0, WP_Mem_Document_Read_Policy::LoginEditOnlyPageOrRecord ) ) {
		return new WP_Error( 'wp_mem_record_not_found', __( 'Page not found or inaccessible.', 'wp-mem' ), array( 'status' => 404 ) );
	}

	$db_id = (int) get_post_meta( $record_id, '_wp_mem_db', true );
	if ( $db_id <= 0 ) {
		return rest_ensure_response( array( 'isRecord' => false ) );
	}

	$db = get_post( $db_id );
	if ( ! ( $db instanceof WP_Post ) || 'wp_mem_db' !== $db->post_type || ! wp_mem_databases_can_read( $db ) ) {
		return rest_ensure_response( array( 'isRecord' => false ) );
	}

	$schema = wp_mem_databases_get_schema( $db->ID );
	return rest_ensure_response(
		array(
			'isRecord' => true,
			'database' => wp_mem_databases_format_database( $db, false ),
			'record'   => wp_mem_databases_format_record( $post, $db->ID, $schema, false ),
			'people'   => wp_mem_databases_list_people(),
		)
	);
}

/**
 * Replace the saved viewId of one embedded wp-mem/database block recursively (#44).
 *
 * @param array<int, array<string, mixed>> $blocks           Parsed Gutenberg blocks.
 * @param int                              $database_id      Target source database ID.
 * @param string                           $previous_view_id Previously stored view ID on the block.
 * @param int                              $occurrence       Zero-based matching occurrence to replace.
 * @param string                           $next_view_id     Replacement view ID (or empty string for default view).
 * @param int                              $seen             Running count of matching blocks seen.
 * @param bool                             $replaced         Set to true once a block is updated.
 * @return array<int, array<string, mixed>>
 */
function wp_mem_databases_replace_embed_view_blocks( array $blocks, int $database_id, string $previous_view_id, int $occurrence, string $next_view_id, int &$seen, bool &$replaced ): array {
	foreach ( $blocks as &$block ) {
		if ( ! is_array( $block ) ) {
			continue;
		}
		if ( ! $replaced && 'wp-mem/database' === ( $block['blockName'] ?? null ) ) {
			$attrs      = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			$block_db   = (int) ( $attrs['databaseId'] ?? 0 );
			$block_view = trim( (string) ( $attrs['viewId'] ?? '' ) );
			if ( $block_db === $database_id && $block_view === $previous_view_id ) {
				if ( $seen === $occurrence ) {
					if ( '' === $next_view_id ) {
						unset( $attrs['viewId'] );
					} else {
						$attrs['viewId'] = $next_view_id;
					}
					$block['attrs'] = $attrs;
					$replaced       = true;
				}
				++$seen;
			}
		}
		if ( ! $replaced && ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			$block['innerBlocks'] = wp_mem_databases_replace_embed_view_blocks(
				$block['innerBlocks'],
				$database_id,
				$previous_view_id,
				$occurrence,
				$next_view_id,
				$seen,
				$replaced
			);
		}
	}
	unset( $block );
	return $blocks;
}


function wp_mem_databases_rest_update_embed( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$page_id = (int) wp_mem_databases_route_param( $request, 'pageId' );
	$page    = function_exists( 'wp_mem_document_get_page' ) ? wp_mem_document_get_page( $page_id ) : get_post( $page_id );
	if ( ! ( $page instanceof WP_Post ) || ! function_exists( 'wp_mem_document_can_edit' ) || ! wp_mem_document_can_edit( $page ) ) {
		return new WP_Error(
			'wp_mem_document_forbidden',
			__( 'You do not have permission to edit this page.', 'wp-mem' ),
			array( 'status' => 403 )
		);
	}

	$params           = $request->get_json_params();
	$params           = is_array( $params ) ? $params : $request->get_params();
	$db_id            = (int) ( $params['databaseId'] ?? 0 );
	$previous_view_id = trim( sanitize_text_field( (string) ( $params['previousViewId'] ?? '' ) ) );
	$next_view_id     = trim( sanitize_text_field( (string) ( $params['viewId'] ?? '' ) ) );
	$occurrence       = max( 0, (int) ( $params['occurrence'] ?? 0 ) );

	$db = wp_mem_databases_load_db_or_error( $db_id, 'read' );
	if ( is_wp_error( $db ) ) {
		return $db;
	}

	$schema = wp_mem_databases_get_schema( $db->ID );
	if ( '' !== $next_view_id ) {
		$checked = wp_mem_databases_resolve_requested_view( $db->ID, $schema, $next_view_id );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}
	}

	$blocks   = parse_blocks( (string) $page->post_content );
	$seen     = 0;
	$replaced = false;
	$updated  = wp_mem_databases_replace_embed_view_blocks(
		$blocks,
		$db->ID,
		$previous_view_id,
		$occurrence,
		$next_view_id,
		$seen,
		$replaced
	);
	if ( ! $replaced ) {
		return new WP_Error(
			'wp_mem_embed_not_found',
			__( 'Matching embedded database block not found on this page.', 'wp-mem' ),
			array( 'status' => 404 )
		);
	}

	$saved = wp_update_post(
		array(
			'ID'            => $page->ID,
			'post_content'  => wp_slash( serialize_blocks( $updated ) ),
			'post_author'   => (int) $page->post_author,
			'post_date'     => $page->post_date,
			'post_date_gmt' => $page->post_date_gmt,
		),
		true
	);
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}

	return rest_ensure_response(
		array(
			'ok'         => true,
			'pageId'     => (int) $page->ID,
			'databaseId' => (int) $db->ID,
			'viewId'     => $next_view_id,
		)
	);
}

/**
 * Dynamic render callback for the wp-mem/database Gutenberg block (#43, #44).
 * Outputs escaped, permission-checked server HTML that hydrates in-place inside wp-mem.
 *
 * @param array<string, mixed> $attributes Block attributes.
 */
function wp_mem_databases_render_block( array $attributes ): string {
	if ( ! is_user_logged_in() ) {
		return '';
	}

	$norm     = wp_mem_databases_normalize_embed_attributes( $attributes );
	$db_id    = $norm['databaseId'];
	$view_id  = $norm['viewId'];
	$layout   = $norm['layout'];
	$per_page = $norm['perPage'];

	if ( $db_id <= 0 ) {
		return '<div class="wm-db-embed wm-db-embed--restricted">' . esc_html__( 'Database unavailable.', 'wp-mem' ) . '</div>';
	}

	$db = get_post( $db_id );
	if ( ! ( $db instanceof WP_Post ) || 'wp_mem_db' !== $db->post_type || ! wp_mem_databases_can_read( $db ) ) {
		return '<div class="wm-db-embed wm-db-embed--restricted">' . esc_html__( 'Database unavailable.', 'wp-mem' ) . '</div>';
	}

	$schema = wp_mem_databases_get_schema( $db->ID );
	$query  = wp_mem_databases_execute_view_query(
		$db,
		array(
			'viewId'  => $view_id,
			'layout'  => $layout,
			'page'    => 1,
			'perPage' => $per_page,
		)
	);
	if ( is_wp_error( $query ) ) {
		global $post;
		$can_edit_page = ( $post instanceof WP_Post )
			&& function_exists( 'wp_mem_document_can_edit' )
			&& wp_mem_document_can_edit( $post );
		$layout_override = '' !== $layout ? wp_mem_databases_resolve_layout( $layout, $schema ) : '';

		$html  = '<div class="wm-db-embed wm-db-embed--restricted" data-wp-mem-embed-db="1"';
		$html .= ' data-embed-state="unavailable"';
		$html .= ' data-embed-reason="view_unavailable"';
		$html .= ' data-per-page="' . esc_attr( (string) $per_page ) . '"';
		$html .= ' data-layout-override="' . esc_attr( $layout_override ) . '"';
		if ( $can_edit_page ) {
			$html .= ' data-db-id="' . esc_attr( (string) $db->ID ) . '"';
			$html .= ' data-view-id="' . esc_attr( $view_id ) . '"';
			$html .= ' data-requested-view-id="' . esc_attr( $view_id ) . '"';
			$html .= ' data-can-edit-page="1"';
		}
		$html .= '>';
		$html .= '<p class="wm-db-embed-unavailable">' . esc_html__( 'Database view unavailable.', 'wp-mem' ) . '</p>';
		$html .= '</div>';
		return $html;
	}

	$schema_map  = wp_mem_databases_schema_map( $schema );
	$active_view = $query['activeView'];
	$visible_ids = is_array( $active_view['visibleFields'] ?? null ) ? $active_view['visibleFields'] : array_keys( $schema_map );
	$records     = $query['records'];
	$can_edit    = wp_mem_databases_can_edit_post( $db );

	$layout_override = '' !== $layout ? wp_mem_databases_resolve_layout( $layout, $schema ) : '';
	$eff_layout      = '' !== $layout_override
		? $layout_override
		: (string) ( $active_view['effectiveLayout'] ?? 'table' );

	$html  = '<div class="wm-db-embed" data-wp-mem-embed-db="1"';
	$html .= ' data-db-id="' . esc_attr( (string) $db->ID ) . '"';
	$html .= ' data-view-id="' . esc_attr( (string) ( $active_view['id'] ?? $view_id ) ) . '"';
	$html .= ' data-requested-view-id="' . esc_attr( $view_id ) . '"';
	$html .= ' data-layout="' . esc_attr( $eff_layout ) . '"';
	$html .= ' data-layout-override="' . esc_attr( $layout_override ) . '"';
	$html .= ' data-per-page="' . esc_attr( (string) $per_page ) . '"';
	$html .= ' data-can-edit="' . ( $can_edit ? '1' : '0' ) . '">';

	$html .= '<div class="wm-db-embed-head">';
	$html .= '<strong class="wm-db-embed-title">' . esc_html( $db->post_title ) . '</strong>';
	if ( ! empty( $active_view['name'] ) ) {
		$html .= '<span class="wm-db-embed-view">' . esc_html( (string) $active_view['name'] ) . '</span>';
	}
	$html .= '</div>';

	if ( empty( $records ) ) {
		$html .= '<p class="wm-db-embed-empty">' . esc_html__( 'No records match this view.', 'wp-mem' ) . '</p>';
	} else {
		$html .= '<table class="wm-db-embed-table"><thead><tr><th>' . esc_html__( 'Title', 'wp-mem' ) . '</th>';
		foreach ( $visible_ids as $fid ) {
			if ( isset( $schema_map[ $fid ] ) ) {
				$html .= '<th>' . esc_html( (string) $schema_map[ $fid ]['name'] ) . '</th>';
			}
		}
		$html .= '</tr></thead><tbody>';

		foreach ( $records as $rec ) {
			$html .= '<tr data-record-id="' . esc_attr( (string) $rec['id'] ) . '">';
			$html .= '<td><a href="' . esc_url( wp_mem_entry_workspace_url() . '#/read/' . (int) $rec['id'] ) . '">' . esc_html( (string) $rec['title'] ) . '</a></td>';
			foreach ( $visible_ids as $fid ) {
				if ( ! isset( $schema_map[ $fid ] ) ) {
					continue;
				}
				$fdef = $schema_map[ $fid ];
				$val  = $rec['fields'][ $fid ] ?? '';
				if ( 'relation' === $fdef['type'] ) {
					$links = array();
					foreach ( ( $rec['resolvedRelations'][ $fid ] ?? array() ) as $rel ) {
						$rel_id    = (int) ( $rel['id'] ?? 0 );
						$rel_title = (string) ( $rel['title'] ?? '' );
						if ( $rel_id > 0 ) {
							$links[] = '<a href="' . esc_url( wp_mem_entry_workspace_url() . '#/read/' . $rel_id ) . '">' . esc_html( $rel_title ) . '</a>';
						}
					}
					$html .= '<td>' . implode( ', ', $links ) . '</td>';
					continue;
				} elseif ( 'person' === $fdef['type'] && is_numeric( $val ) && (int) $val > 0 ) {
					$u       = get_userdata( (int) $val );
					$display = $u ? $u->display_name : '';
				} elseif ( is_array( $val ) ) {
					$display = implode( ', ', array_map( 'strval', $val ) );
				} else {
					$display = (string) $val;
				}
				$html .= '<td>' . esc_html( $display ) . '</td>';
			}
			$html .= '</tr>';
		}

		$html .= '</tbody></table>';
	}

	$html .= '</div>';
	return $html;
}
