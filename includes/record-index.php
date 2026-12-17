<?php
/**
 * Derived, per-site lookup index. Post meta remains authoritative. The empty
 * field key is one membership row, including when a record has no properties.
 * Repeated values (tags and relation targets) occupy successive positions.
 */
defined( 'ABSPATH' ) || exit;

const WP_MEM_INDEX_VERSION = 1;
add_action( 'init', 'wp_mem_index_install', 20 );
add_action( 'wp_mem_reindex', 'wp_mem_index_batch' );
add_action( 'added_post_meta', 'wp_mem_index_on_meta', 10, 3 );
add_action( 'updated_post_meta', 'wp_mem_index_on_meta', 10, 3 );
add_action( 'deleted_post_meta', 'wp_mem_index_on_meta', 10, 3 );
add_action( 'deleted_post', 'wp_mem_index_delete', 10, 2 );

function wp_mem_schema_version( $db_id ) {
	return max( 1, (int) get_post_meta( $db_id, '_wp_mem_db_schema_version', true ) );
}

function wp_mem_index_installed() {
	return WP_MEM_INDEX_VERSION === (int) get_option( 'wp_mem_index_version' );
}

function wp_mem_index_ready( $db_id ) {
	return wp_mem_index_installed() && false === get_option( 'wp_mem_index_cursor' )
		&& '' === get_post_meta( $db_id, '_wp_mem_index_cursor', true );
}

function wp_mem_migrate_record_pages() {
	global $wpdb;
	// Change only the post type. A wp_update_post() here would write new
	// modification dates, trigger content filters and possibly make revisions.
	do {
		$ids = $wpdb->get_col(
			"SELECT DISTINCT p.ID FROM $wpdb->posts p
			INNER JOIN $wpdb->postmeta m ON p.ID=m.post_id AND m.meta_key='_wp_mem_db'
			INNER JOIN $wpdb->posts d ON d.ID=m.meta_value AND d.post_type='wp_mem_db'
			WHERE p.post_type='page' ORDER BY p.ID LIMIT 100"
		);
		if ( $wpdb->last_error ) {
			return false;
		}
		if ( $ids ) {
			$list = implode( ',', array_map( 'intval', $ids ) );
			if ( ! $wpdb->query( "UPDATE $wpdb->posts SET post_type='wp_mem_record' WHERE post_type='page' AND ID IN ($list)" ) ) {
				return false;
			}
			foreach ( $ids as $id ) {
				clean_post_cache( $id );
			}
		}
	} while ( count( $ids ) === 100 );

	return true;
}

function wp_mem_index_install() {
	global $wpdb;
	if ( wp_mem_index_installed() || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	// Moving legacy records out of public Pages must also work on hosts
	// that allow updates but do not grant CREATE TABLE to the WordPress user.
	if ( ! wp_mem_migrate_record_pages() ) {
		return;
	}
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$table = $wpdb->prefix . 'wp_mem_values';
	$collation = $wpdb->get_charset_collate();
	dbDelta( "CREATE TABLE $table (
		record_id bigint(20) unsigned NOT NULL,
		db_id bigint(20) unsigned NOT NULL,
		field_key varchar(64) NOT NULL,
		slot int(10) unsigned NOT NULL,
		text_value longtext NULL,
		num_value double NULL,
		PRIMARY KEY  (record_id,field_key,slot),
		KEY by_text (db_id,field_key,text_value(100),record_id),
		KEY by_number (db_id,field_key,num_value,record_id)
	) $collation;" );
	if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
		return;
	}

	update_option( 'wp_mem_index_cursor', 0, false );
	update_option( 'wp_mem_index_version', WP_MEM_INDEX_VERSION, false );
	wp_mem_index_batch();
}

/** Mark a database (or the whole site) for a resumable rebuild. */
function wp_mem_index_rebuild( $db_id = 0 ) {
	if ( $db_id ) {
		update_post_meta( $db_id, '_wp_mem_index_cursor', 0 );
	} else {
		update_option( 'wp_mem_index_cursor', 0, false );
	}
	if ( ! wp_next_scheduled( 'wp_mem_reindex', array( $db_id ) ) ) {
		wp_schedule_single_event( time() + 1, 'wp_mem_reindex', array( $db_id ) );
	}
}

function wp_mem_index_batch( $db_id = 0 ) {
	global $wpdb;
	$cursor = $db_id ? get_post_meta( $db_id, '_wp_mem_index_cursor', true ) : get_option( 'wp_mem_index_cursor' );
	if ( ! wp_mem_index_installed() || '' === $cursor || false === $cursor ) {
		return;
	}
	$join = $db_id ? $wpdb->prepare( "INNER JOIN $wpdb->postmeta m ON m.post_id=p.ID AND m.meta_key='_wp_mem_db' AND m.meta_value=%s", $db_id ) : '';
	$ids  = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM $wpdb->posts p $join WHERE p.post_type='wp_mem_record' AND p.ID>%d ORDER BY p.ID LIMIT 100", $cursor ) );
	$ok   = ! $wpdb->last_error;
	foreach ( $ids as $id ) {
		if ( ! wp_mem_index_record( $id ) ) {
			$ok = false;
			break;
		}
		$cursor = (int) $id;
	}
	if ( $ok && count( $ids ) < 100 ) {
		$db_id ? delete_post_meta( $db_id, '_wp_mem_index_cursor' ) : delete_option( 'wp_mem_index_cursor' );
		return;
	}
	$db_id ? update_post_meta( $db_id, '_wp_mem_index_cursor', $cursor ) : update_option( 'wp_mem_index_cursor', $cursor, false );
	wp_schedule_single_event( time() + ( $ok ? 1 : 300 ), 'wp_mem_reindex', array( $db_id ) );
}

function wp_mem_index_on_meta( $meta_id, $id, $key ) {
	if ( '_wp_mem_db_schema' === $key ) {
		$version = (int) get_post_meta( $id, '_wp_mem_db_schema_version', true );
		$initial = 'added_post_meta' === current_filter() && ! $version;
		if ( $initial && wp_mem_index_installed() ) {
			// A migrated database may have relied on the implicit default schema.
			global $wpdb;
			$table = $wpdb->prefix . 'wp_mem_values';
			$initial = ! $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM $table WHERE db_id=%d LIMIT 1", $id ) );
		}
		update_post_meta( $id, '_wp_mem_db_schema_version', $initial ? 1 : max( 1, $version ) + 1 );
		if ( ! $initial && wp_mem_index_installed() ) {
			// A changed default can affect a record without an explicit value.
			wp_mem_index_rebuild( $id );
			wp_mem_index_batch( $id );
		}
		return;
	}
	if ( in_array( $key, array( '_wp_mem_db', '_wp_mem_fields' ), true ) && wp_mem_index_installed()
		&& 'wp_mem_record' === get_post_type( $id ) && ! wp_mem_index_record( $id ) ) {
		wp_mem_index_rebuild();
	}
}

function wp_mem_index_delete( $id, $post ) {
	global $wpdb;
	if ( 'wp_mem_record' === $post->post_type && wp_mem_index_installed() ) {
		$wpdb->delete( $wpdb->prefix . 'wp_mem_values', array( 'record_id' => $id ), array( '%d' ) );
	}
}

function wp_mem_index_record( $id ) {
	global $wpdb;
	$table = $wpdb->prefix . 'wp_mem_values';
	$db_id = (int) get_post_meta( $id, '_wp_mem_db', true );
	if ( ! $db_id || 'wp_mem_db' !== get_post_type( $db_id ) ) {
		return false !== $wpdb->delete( $table, array( 'record_id' => $id ), array( '%d' ) );
	}
	$values = (array) get_post_meta( $id, '_wp_mem_fields', true );
	$limits = array( "WHEN '' THEN 1" );
	$rows   = array( $wpdb->prepare( "(%d,%d,'',0,NULL,NULL)", $id, $db_id ) );
	foreach ( wp_mem_databases_get_schema( $db_id ) as $field ) {
		$key = $field['id'];
		$value = array_key_exists( $key, $values ) ? $values[ $key ] : ( $field['default'] ?? null );
		$slot = 0;
		foreach ( (array) $value as $item ) {
			if ( null === $item || '' === $item || ! is_scalar( $item ) ) {
				continue;
			}
			$numeric = in_array( $field['type'], array( 'number', 'relation', 'person', 'boolean' ), true );
			$number  = $numeric ? $wpdb->prepare( '%.17f', (float) $item ) : 'NULL';
			$text    = is_bool( $item ) ? ( $item ? 'true' : 'false' ) : (string) $item;
			$rows[]  = $wpdb->prepare( "(%d,%d,%s,%d,%s,$number)", $id, $db_id, $key, $slot++, $text );
		}
		if ( $slot ) {
			$limits[] = $wpdb->prepare( 'WHEN %s THEN %d', $key, $slot );
		}
	}
	// Replace all live slots together before pruning stale values. Deleting
	// first would temporarily remove the record from every concurrent query.
	if ( false === $wpdb->query( "REPLACE INTO $table (record_id,db_id,field_key,slot,text_value,num_value) VALUES " . implode( ',', $rows ) ) ) {
		return false;
	}
	$case = 'CASE field_key ' . implode( ' ', $limits ) . ' ELSE 0 END';
	return false !== $wpdb->query( $wpdb->prepare( "DELETE FROM $table WHERE record_id=%d AND slot >= $case", $id ) );
}
