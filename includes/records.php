<?php
/**
 * Database records keep their post IDs, revisions and block content, but never
 * participate in the public Pages collection or the public query loop.
 */
defined( 'ABSPATH' ) || exit;

add_action( 'init', 'wp_mem_register_records', 9 );
add_filter( 'map_meta_cap', 'wp_mem_record_parent_caps', 10, 4 );
add_filter( 'rest_request_before_callbacks', 'wp_mem_record_rest_access', 10, 3 );
add_action( 'pre_get_comments', 'wp_mem_record_public_comments' );
add_action( 'save_post_wp_mem_record', 'wp_mem_record_saved', 10, 3 );

// Core's comment endpoints ask the post controller for access without going
// through the record route. A published record still requires database access.
if ( class_exists( 'WP_REST_Posts_Controller' ) ) {
	class WP_Mem_Record_Posts_Controller extends WP_REST_Posts_Controller {
		public function check_read_permission( $post ) {
			return wp_mem_databases_can_read_post( $post ) && parent::check_read_permission( $post );
		}
	}
}

/** Exclude workspace discussions from guest comment feeds, widgets and REST totals. */
function wp_mem_record_public_comments( $query ) {
	if ( is_user_logged_in() || is_admin() || wp_doing_cron() ) {
		return;
	}
	$internal = array( 'wp_mem_record', 'wp_mem_db' );
	if ( ! empty( $query->query_vars['post_id'] ) && ! in_array( get_post_type( $query->query_vars['post_id'] ), $internal, true ) ) {
		return;
	}
	$types = wp_parse_list( $query->query_vars['post_type'] );
	if ( ! $types || in_array( 'any', $types, true ) ) {
		$types = get_post_types();
	}
	$query->query_vars['post_type'] = array_diff( $types, $internal );
	if ( ! $query->query_vars['post_type'] ) {
		// An empty post type list means all post types to WP_Comment_Query.
		$query->query_vars['comment__in'] = array( 0 );
	}
}

/** Invalidate open property editors when Gutenberg saves a title or body. */
function wp_mem_record_saved( $id, $post, $update ) {
	if ( ! $update || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
		return;
	}
	$revision = max( 1, (int) get_post_meta( $id, '_wp_mem_record_rev', true ) );
	update_post_meta( $id, '_wp_mem_record_rev', $revision + 1 );
	update_post_meta( $id, '_wp_mem_last_editor', get_current_user_id() );
	update_post_meta( $id, '_wp_mem_modified_at', current_time( 'mysql', true ) );
}

function wp_mem_register_records() {
	if ( function_exists( 'wp_register_entity_fields' ) ) {
		wp_register_script_module( 'wp-mem/record', WP_MEM_URL . 'assets/admin/record.mjs', array(), WP_MEM_VERSION );
	}
	register_post_type(
		'wp_mem_record',
		array(
			'labels'              => array(
				'name'          => __( 'Records', 'wp-mem' ),
				'singular_name' => __( 'Record', 'wp-mem' ),
			),
			'public'              => false,
			'publicly_queryable'  => false,
			'exclude_from_search' => true,
			'show_in_nav_menus'   => false,
			'show_ui'             => true, // post.php hosts the embedded block editor.
			'show_in_menu'        => false,
			'show_in_admin_bar'   => false,
			'show_in_rest'        => true,
			'rest_controller_class' => WP_Mem_Record_Posts_Controller::class,
			'rewrite'             => false,
			'query_var'           => false,
			'capability_type'     => 'page',
			'capabilities'        => array( 'create_posts' => 'do_not_allow' ),
			'map_meta_cap'        => true,
			'supports'            => array( 'title', 'editor', 'author', 'revisions', 'comments' ),
		)
	);
}

function wp_mem_record_has_parent_access( $record_id, $user_id ) {
	$db_id = (int) get_post_meta( $record_id, '_wp_mem_db', true );
	$db    = $db_id ? get_post( $db_id ) : null;
	if ( ! $user_id || ! $db || 'wp_mem_db' !== $db->post_type || ! in_array( $db->post_status, array( 'publish', 'private', 'draft', 'pending', 'future' ), true ) ) {
		return false;
	}
	if ( ! empty( $db->post_password ) ) {
		return user_can( $user_id, 'edit_post', $db_id );
	}
	$edit = ! in_array( $db->post_status, array( 'private', 'publish' ), true );
	if ( user_can( $user_id, $edit ? 'edit_post' : 'read_post', $db_id ) ) {
		return true;
	}
	return function_exists( 'wp_mem_sharing_can' ) && wp_mem_sharing_can( $db_id, 'read', $user_id );
}

function wp_mem_record_has_parent_edit_access( $record_id, $user_id ) {
	if ( ! wp_mem_record_has_parent_access( $record_id, $user_id ) ) {
		return false;
	}
	$db_id = (int) get_post_meta( $record_id, '_wp_mem_db', true );
	if ( $db_id <= 0 ) {
		return false;
	}
	if ( user_can( $user_id, 'edit_post', $db_id ) ) {
		return true;
	}
	return function_exists( 'wp_mem_sharing_can' ) && wp_mem_sharing_can( $db_id, 'edit', $user_id );
}

// Gate editor, revision, trash and direct post.php requests as well as wp-mem.
function wp_mem_record_parent_caps( $caps, $cap, $user_id, $args ) {
	if ( ! empty( $args[0] ) && in_array( $cap, array( 'edit_post', 'read_post', 'delete_post', 'edit_page', 'read_page', 'delete_page' ), true )
		&& 'wp_mem_record' === get_post_type( (int) $args[0] ) ) {
		$requires_edit = in_array( $cap, array( 'edit_post', 'delete_post', 'edit_page', 'delete_page' ), true );
		$allowed       = $requires_edit
			? wp_mem_record_has_parent_edit_access( (int) $args[0], $user_id )
			: wp_mem_record_has_parent_access( (int) $args[0], $user_id );
		if ( ! $allowed ) {
			return array( 'do_not_allow' );
		}
	}
	return $caps;
}

/**
 * Gutenberg needs the item and autosave routes. Core otherwise treats published
 * items as readable to anonymous REST clients, even on a non-public post type.
 * Collection reads go through the database endpoint with its own view policy.
 */
function wp_mem_record_rest_access( $response, $handler, $request ) {
	if ( ! preg_match( '#^/wp/v2/wp_mem_record(?:/(\d+))?(?:/|$)#i', $request->get_route(), $match ) || 'OPTIONS' === $request->get_method() ) {
		return $response;
	}
	if ( ! empty( $match[1] ) && is_user_logged_in() && 'wp_mem_record' === get_post_type( (int) $match[1] )
		&& current_user_can( 'edit_post', (int) $match[1] ) ) {
		return $response;
	}
	return new WP_Error( 'wp_mem_record_forbidden', __( 'Use an accessible workspace database to read records.', 'wp-mem' ), array( 'status' => 403 ) );
}

// Only common attributes belong in the site-wide registry. Database-specific
// property names and options travel in the authorized database response.
add_action( 'wp_entity_fields_api_init', 'wp_mem_register_record_field' );
add_action( 'wp_entity_actions_api_init', 'wp_mem_register_record_action' );
add_action( 'rest_api_init', 'wp_mem_register_record_attributes' );

function wp_mem_register_record_field() {
	wp_register_entity_fields(
		'wp-mem', 'postType', 'wp_mem_record',
		array(
			array(
				'id'            => 'wp_mem_database',
				'label'         => __( 'Database', 'wp-mem' ),
				'type'          => 'text',
				'enableSorting' => false,
				'filterBy'      => false,
			),
		),
		'wp-mem/record'
	);
}

function wp_mem_register_record_action() {
	wp_register_entity_actions(
		'wp-mem', 'postType', 'wp_mem_record',
		array( array( 'id' => 'wp-mem-open', 'label' => __( 'Open in wp-mem', 'wp-mem' ) ) ),
		'wp-mem/record'
	);
}

function wp_mem_register_record_attributes() {
	if ( ! function_exists( 'register_rest_field' ) ) {
		return;
	}
	foreach ( array( 'wp_mem_database', 'wp_mem_record_url' ) as $field ) {
		register_rest_field(
			'wp_mem_record',
			$field,
			array(
				'schema'       => array( 'type' => 'string', 'readonly' => true, 'context' => array( 'edit' ) ),
				'get_callback' => static function ( $item ) use ( $field ) {
					$id = (int) ( $item['id'] ?? 0 );
					if ( ! $id || ! current_user_can( 'edit_post', $id ) ) {
						return '';
					}
					return 'wp_mem_database' === $field
						? get_the_title( (int) get_post_meta( $id, '_wp_mem_db', true ) )
						: wp_mem_entry_workspace_url() . '#/read/' . $id;
				},
			)
		);
	}
}
