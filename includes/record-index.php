<?php
/**
 * Derived, per-site lookup index. Post meta remains authoritative. The empty
 * field key is one membership row, including when a record has no properties.
 * Repeated values (tags and relation targets) occupy successive positions.
 */
defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'wp_mem_meta_cas_read_rows' ) && is_file( __DIR__ . '/meta-cas.php' ) ) {
	require_once __DIR__ . '/meta-cas.php';
}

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

/**
 * Return the canonical lowest-meta_id row from a postmeta row list.
 *
 * @param list<array{meta_id: int, meta_value: string}> $rows Postmeta rows.
 * @return array{meta_id: int, meta_value: string}|null
 */
function wp_mem_schema_version_primary_row( array $rows ) {
	if ( empty( $rows ) ) {
		return null;
	}
	$primary = $rows[0];
	foreach ( $rows as $row ) {
		if ( (int) $row['meta_id'] < (int) $primary['meta_id'] ) {
			$primary = $row;
		}
	}
	return $primary;
}

/**
 * Read the authoritative _wp_mem_db_schema_version directly from storage,
 * bypassing any stale post_meta object cache.
 *
 * @param int $db_id Database post ID.
 * @return int Positive schema version (>= 1).
 */
function wp_mem_schema_version_fresh( $db_id ) {
	$db_id = (int) $db_id;
	if ( $db_id <= 0 ) {
		return 1;
	}
	if ( function_exists( 'wp_mem_meta_cas_read_rows' ) ) {
		if ( function_exists( 'wp_mem_meta_cas_forget_cache' ) ) {
			wp_mem_meta_cas_forget_cache( $db_id );
		}
		$rows = wp_mem_meta_cas_read_rows( $db_id, '_wp_mem_db_schema_version' );
		if ( is_array( $rows ) ) {
			$primary = wp_mem_schema_version_primary_row( $rows );
			return null === $primary ? 1 : max( 1, (int) $primary['meta_value'] );
		}
	}
	return wp_mem_schema_version( $db_id );
}

/**
 * Atomically compare-and-swap a database's _wp_mem_db_schema_version from
 * $expected_version to $expected_version + 1 via the canonical postmeta CAS layer.
 *
 * Works on both MySQL and SQLite, failing closed when storage is unavailable
 * and serializing legacy first-write initialization through includes/locks.php.
 *
 * @param int $db_id            Database post ID.
 * @param int $expected_version Expected current schemaVersion (>= 1).
 * @param int $version_meta_id  Optional output parameter set to the updated/inserted meta_id.
 * @return int|false New schemaVersion ($expected_version + 1) on success, or false on mismatch/error.
 */
function wp_mem_schema_version_cas( $db_id, $expected_version, &$version_meta_id = 0 ) {
	$db_id            = (int) $db_id;
	$expected_version = (int) $expected_version;
	$version_meta_id  = 0;
	if ( $db_id <= 0 || $expected_version < 1 ) {
		return false;
	}
	if ( ! function_exists( 'wp_mem_meta_cas_read_rows' )
		|| ! function_exists( 'wp_mem_meta_cas_update_row' )
		|| ! function_exists( 'wp_mem_meta_cas_int' ) ) {
		return false;
	}

	$next_version = $expected_version + 1;
	if ( function_exists( 'wp_mem_meta_cas_forget_cache' ) ) {
		wp_mem_meta_cas_forget_cache( $db_id );
	}
	$rows = wp_mem_meta_cas_read_rows( $db_id, '_wp_mem_db_schema_version' );
	if ( null === $rows ) {
		return false;
	}

	if ( empty( $rows ) ) {
		// Legacy/migrated database with no explicit version row yet (implicit version 1).
		if ( 1 !== $expected_version ) {
			return false;
		}
		if ( ! wp_mem_meta_cas_int( $db_id, '_wp_mem_db_schema_version', null, $next_version ) ) {
			return false;
		}
		$after_rows = wp_mem_meta_cas_read_rows( $db_id, '_wp_mem_db_schema_version' );
		$primary    = is_array( $after_rows ) ? wp_mem_schema_version_primary_row( $after_rows ) : null;
		if ( null !== $primary ) {
			$version_meta_id = (int) $primary['meta_id'];
		}
		return $next_version;
	}

	$primary = wp_mem_schema_version_primary_row( $rows );
	if ( null === $primary ) {
		return false;
	}
	$raw_value = (string) $primary['meta_value'];
	$current   = max( 1, (int) $raw_value );
	if ( $current !== $expected_version ) {
		return false;
	}
	$meta_id = (int) $primary['meta_id'];
	if ( ! wp_mem_meta_cas_update_row( $db_id, '_wp_mem_db_schema_version', $raw_value, (string) $next_version, $meta_id ) ) {
		return false;
	}
	$version_meta_id = $meta_id;
	return $next_version;
}

/**
 * Conditionally roll back a previously CAS-bumped _wp_mem_db_schema_version
 * only if it still holds $from_version.
 *
 * @param int $db_id           Database post ID.
 * @param int $from_version    Version written by the aborted commit.
 * @param int $to_version      Prior version to restore.
 * @param int $version_meta_id Optional exact meta_id updated/inserted by CAS.
 * @return bool True when the version still matched $from_version and was rolled back.
 */
function wp_mem_schema_version_rollback( $db_id, $from_version, $to_version, $version_meta_id = 0 ) {
	$db_id           = (int) $db_id;
	$from_version    = (int) $from_version;
	$to_version      = max( 1, (int) $to_version );
	$version_meta_id = (int) $version_meta_id;
	if ( $db_id <= 0 || $from_version < 1 ) {
		return false;
	}
	if ( $version_meta_id > 0 && function_exists( 'wp_mem_meta_cas_update_row' ) ) {
		return wp_mem_meta_cas_update_row(
			$db_id,
			'_wp_mem_db_schema_version',
			(string) $from_version,
			(string) $to_version,
			$version_meta_id
		);
	}
	if ( function_exists( 'wp_mem_meta_cas_int' ) ) {
		return wp_mem_meta_cas_int( $db_id, '_wp_mem_db_schema_version', $from_version, $to_version );
	}
	return false;
}

/**
 * Commit a database schema change atomically using a version compare-and-swap.
 *
 * Returns rollback metadata on success so multi-database reciprocal commits can
 * undo earlier target writes cleanly if a later database fails.
 *
 * @param int                              $db_id            Database post ID.
 * @param int                              $expected_version Expected current schemaVersion (>= 1).
 * @param array<int, array<string, mixed>> $next_schema      Validated replacement schema.
 * @param string                           $conflict_message Optional custom 409 error message.
 * @return array{db_id: int, prev_version: int, next_version: int, version_meta_id: int, had_meta: bool, schema: mixed}|WP_Error
 */
function wp_mem_schema_commit( $db_id, $expected_version, $next_schema, $conflict_message = '' ) {
	$db_id            = (int) $db_id;
	$expected_version = (int) $expected_version;

	if ( function_exists( 'wp_cache_delete' ) ) {
		wp_cache_delete( $db_id, 'post_meta' );
	}
	$raw_existing = get_post_meta( $db_id, '_wp_mem_db_schema', true );
	$had_meta     = is_array( $raw_existing );

	$version_meta_id = 0;
	$next_version    = wp_mem_schema_version_cas( $db_id, $expected_version, $version_meta_id );
	if ( false === $next_version ) {
		return new WP_Error(
			'stale_schema',
			'' !== $conflict_message ? $conflict_message : __( 'The database properties have changed. Reload before saving.', 'wp-mem' ),
			array( 'status' => 409 )
		);
	}

	$GLOBALS['wp_mem_schema_version_cas_active'][ $db_id ] = true;
	try {
		if ( $raw_existing !== $next_schema ) {
			$saved = update_post_meta( $db_id, '_wp_mem_db_schema', $next_schema );
			if ( false === $saved ) {
				wp_mem_schema_version_rollback( $db_id, $next_version, $expected_version, $version_meta_id );
				return new WP_Error(
					'wp_mem_schema_save_failed',
					__( 'Could not save the database properties.', 'wp-mem' ),
					array( 'status' => 500 )
				);
			}
		}
	} finally {
		unset( $GLOBALS['wp_mem_schema_version_cas_active'][ $db_id ] );
	}

	return array(
		'db_id'           => $db_id,
		'prev_version'    => $expected_version,
		'next_version'    => $next_version,
		'version_meta_id' => $version_meta_id,
		'had_meta'        => $had_meta,
		'schema'          => $raw_existing,
	);
}

/**
 * Roll back a committed schema entry returned by wp_mem_schema_commit().
 *
 * Conditionally rolls back _wp_mem_db_schema_version first (scoped to the exact
 * CAS meta_id when known); if another writer already advanced past next_version,
 * aborts without overwriting the newer schema.
 *
 * @param array<string, mixed> $entry Commit metadata returned by wp_mem_schema_commit().
 * @return bool True when the rollback applied, false when skipped or failed.
 */
function wp_mem_schema_rollback_entry( array $entry ) {
	$db_id = (int) ( $entry['db_id'] ?? 0 );
	if ( $db_id <= 0 ) {
		return false;
	}
	if ( ! empty( $entry['next_version'] ) && ! empty( $entry['prev_version'] ) ) {
		$rolled_back = wp_mem_schema_version_rollback(
			$db_id,
			(int) $entry['next_version'],
			(int) $entry['prev_version'],
			(int) ( $entry['version_meta_id'] ?? 0 )
		);
		if ( ! $rolled_back ) {
			return false;
		}
	}
	$GLOBALS['wp_mem_schema_version_cas_active'][ $db_id ] = true;
	$restored = true;
	try {
		if ( array_key_exists( 'had_meta', $entry ) && ! $entry['had_meta'] ) {
			$restored = false !== delete_post_meta( $db_id, '_wp_mem_db_schema' );
		} elseif ( array_key_exists( 'schema', $entry ) ) {
			$current = get_post_meta( $db_id, '_wp_mem_db_schema', true );
			if ( $current !== $entry['schema'] ) {
				$restored = false !== update_post_meta( $db_id, '_wp_mem_db_schema', $entry['schema'] );
			}
		}
	} finally {
		unset( $GLOBALS['wp_mem_schema_version_cas_active'][ $db_id ] );
	}
	return $restored;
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
			$int_ids = array_map( 'intval', $ids );
			foreach ( $int_ids as $int_id ) {
				$updated = $wpdb->update(
					$wpdb->posts,
					array( 'post_type' => 'wp_mem_record' ),
					array(
						'ID'        => $int_id,
						'post_type' => 'page',
					),
					array( '%s' ),
					array( '%d', '%s' )
				);
				if ( false === $updated ) {
					return false;
				}
			}
			$updated = true;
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
	if ( $db_id ) {
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id=p.ID AND m.meta_key='_wp_mem_db' AND m.meta_value=%s WHERE p.post_type='wp_mem_record' AND p.ID>%d ORDER BY p.ID LIMIT 100",
				$db_id,
				$cursor
			)
		);
	} else {
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type='wp_mem_record' AND p.ID>%d ORDER BY p.ID LIMIT 100",
				$cursor
			)
		);
	}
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
		$db_id = (int) $id;
		if ( ! empty( $GLOBALS['wp_mem_schema_version_cas_active'][ $db_id ] ) ) {
			if ( wp_mem_index_installed() ) {
				// A changed default can affect a record without an explicit value.
				wp_mem_index_rebuild( $db_id );
				wp_mem_index_batch( $db_id );
			}
			return;
		}
		$version = (int) get_post_meta( $db_id, '_wp_mem_db_schema_version', true );
		$initial = 'added_post_meta' === current_filter() && ! $version;
		if ( $initial && wp_mem_index_installed() ) {
			// A migrated database may have relied on the implicit default schema.
			global $wpdb;
			$table = $wpdb->prefix . 'wp_mem_values';
			$initial = ! $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE db_id=%d LIMIT 1', $table, $db_id ) );
		}
		update_post_meta( $db_id, '_wp_mem_db_schema_version', $initial ? 1 : max( 1, $version ) + 1 );
		if ( ! $initial && wp_mem_index_installed() ) {
			// A changed default can affect a record without an explicit value.
			wp_mem_index_rebuild( $db_id );
			wp_mem_index_batch( $db_id );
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
	$keep   = array( '' => 1 );
	$rows   = array(
		array(
			'record_id'  => $id,
			'db_id'      => $db_id,
			'field_key'  => '',
			'slot'       => 0,
			'text_value' => null,
			'num_value'  => null,
		),
	);
	foreach ( wp_mem_databases_get_schema( $db_id ) as $field ) {
		$key = $field['id'];
		$value = array_key_exists( $key, $values ) ? $values[ $key ] : ( $field['default'] ?? null );
		$slot = 0;
		foreach ( (array) $value as $item ) {
			if ( null === $item || '' === $item || ! is_scalar( $item ) ) {
				continue;
			}
			$numeric = in_array( $field['type'], array( 'number', 'relation', 'person', 'boolean' ), true );
			$text    = is_bool( $item ) ? ( $item ? 'true' : 'false' ) : (string) $item;
			$rows[]  = array(
				'record_id'  => $id,
				'db_id'      => $db_id,
				'field_key'  => $key,
				'slot'       => $slot,
				'text_value' => $text,
				'num_value'  => $numeric ? sprintf( '%.17F', (float) $item ) : null,
			);
			++$slot;
		}
		if ( $slot ) {
			$keep[ $key ] = $slot;
		}
	}
	// Replace all live slots together before pruning stale values. Deleting
	// first would temporarily remove the record from every concurrent query.
	foreach ( $rows as $row ) {
		if ( false === $wpdb->replace( $table, $row ) ) {
			return false;
		}
	}
	$existing = $wpdb->get_results( $wpdb->prepare( 'SELECT field_key, slot FROM %i WHERE record_id=%d', $table, $id ) );
	if ( ! is_array( $existing ) ) {
		return false;
	}
	foreach ( $existing as $existing_row ) {
		$limit = $keep[ (string) $existing_row->field_key ] ?? 0;
		if ( (int) $existing_row->slot >= (int) $limit ) {
			if ( false === $wpdb->delete(
				$table,
				array(
					'record_id' => $id,
					'field_key' => (string) $existing_row->field_key,
					'slot'      => (int) $existing_row->slot,
				),
				array( '%d', '%s', '%d' )
			) ) {
				return false;
			}
		}
	}
	return true;
}
