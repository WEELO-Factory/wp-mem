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

/**
 * Read the authoritative _wp_mem_db_schema_version directly from storage,
 * bypassing any stale post_meta object cache.
 *
 * @param int $db_id Database post ID.
 * @return int Positive schema version (>= 1).
 */
function wp_mem_schema_version_fresh( $db_id ) {
	global $wpdb;
	$db_id = (int) $db_id;
	if ( $db_id <= 0 ) {
		return 1;
	}
	if ( is_object( $wpdb ) && ! empty( $wpdb->postmeta ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'get_var' ) ) {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $db_id, 'post_meta' );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Optimistic concurrency requires live DB version.
		$raw = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_wp_mem_db_schema_version' ORDER BY meta_id ASC LIMIT 1",
				$db_id
			)
		);
		return max( 1, (int) $raw );
	}
	return wp_mem_schema_version( $db_id );
}

/**
 * Atomically compare-and-swap a database's _wp_mem_db_schema_version from
 * $expected_version to $expected_version + 1.
 *
 * Works on both MySQL and SQLite by issuing a conditional SQL UPDATE against
 * the authoritative postmeta row. Callers hold the per-database schema lock
 * so initial-row insertion on legacy databases cannot race either.
 *
 * @param int $db_id            Database post ID.
 * @param int $expected_version Expected current schemaVersion (>= 1).
 * @param int $version_meta_id  Optional output parameter set to the updated/inserted meta_id.
 * @return int|false New schemaVersion ($expected_version + 1) on success, or false on mismatch/error.
 */
function wp_mem_schema_version_cas( $db_id, $expected_version, &$version_meta_id = 0 ) {
	global $wpdb;
	$db_id            = (int) $db_id;
	$expected_version = (int) $expected_version;
	$version_meta_id  = 0;
	if ( $db_id <= 0 || $expected_version < 1 ) {
		return false;
	}
	$next_version = $expected_version + 1;

	if ( is_object( $wpdb ) && ! empty( $wpdb->postmeta ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'get_row' ) && method_exists( $wpdb, 'query' ) ) {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $db_id, 'post_meta' );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic CAS reads live postmeta row.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_wp_mem_db_schema_version' ORDER BY meta_id ASC LIMIT 1",
				$db_id
			)
		);
		if ( ! empty( $wpdb->last_error ) ) {
			return false;
		}
		if ( $row ) {
			$raw_value = (string) $row->meta_value;
			$current   = max( 1, (int) $raw_value );
			if ( $current !== $expected_version ) {
				return false;
			}
			$meta_id = (int) $row->meta_id;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic conditional compare-and-swap on schema version.
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_id = %d AND post_id = %d AND meta_key = '_wp_mem_db_schema_version' AND meta_value = %s",
					(string) $next_version,
					$meta_id,
					$db_id,
					$raw_value
				)
			);
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $db_id, 'post_meta' );
			}
			if ( 1 === (int) $updated ) {
				$version_meta_id = $meta_id;
				return $next_version;
			}
			return false;
		}

		// Legacy/migrated database with no explicit version row yet (implicit version 1).
		if ( 1 !== $expected_version ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Insert bumped version row under per-database schema lock.
		$inserted = $wpdb->insert(
			$wpdb->postmeta,
			array(
				'post_id'    => $db_id,
				'meta_key'   => '_wp_mem_db_schema_version',
				'meta_value' => (string) $next_version,
			),
			array( '%d', '%s', '%s' )
		);
		$inserted_id = isset( $wpdb->insert_id ) ? (int) $wpdb->insert_id : 0;
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $db_id, 'post_meta' );
		}
		if ( false !== $inserted && 1 === (int) $inserted ) {
			$version_meta_id = $inserted_id;
			return $next_version;
		}
		return false;
	}

	if ( wp_mem_schema_version( $db_id ) !== $expected_version ) {
		return false;
	}
	update_post_meta( $db_id, '_wp_mem_db_schema_version', $next_version );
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
	global $wpdb;
	$db_id           = (int) $db_id;
	$from_version    = (int) $from_version;
	$to_version      = max( 1, (int) $to_version );
	$version_meta_id = (int) $version_meta_id;
	if ( $db_id <= 0 || $from_version < 1 ) {
		return false;
	}
	if ( is_object( $wpdb ) && ! empty( $wpdb->postmeta ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'query' ) ) {
		if ( $version_meta_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Scoped conditional rollback of exact CAS meta_id row.
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_id = %d AND post_id = %d AND meta_key = '_wp_mem_db_schema_version' AND meta_value = %s",
					(string) $to_version,
					$version_meta_id,
					$db_id,
					(string) $from_version
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional rollback of aborted CAS version bump.
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE post_id = %d AND meta_key = '_wp_mem_db_schema_version' AND meta_value = %s",
					(string) $to_version,
					$db_id,
					(string) $from_version
				)
			);
		}
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $db_id, 'post_meta' );
		}
		return false !== $updated && (int) $updated >= 1;
	}
	if ( wp_mem_schema_version( $db_id ) === $from_version ) {
		update_post_meta( $db_id, '_wp_mem_db_schema_version', $to_version );
		return true;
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
			$int_ids      = array_map( 'intval', $ids );
			$placeholders = implode( ',', array_fill( 0, count( $int_ids ), '%d' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Dynamic %d placeholder list generated by array_fill() matches $int_ids count.
			$updated      = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_type='wp_mem_record' WHERE post_type='page' AND ID IN ($placeholders)", $int_ids ) );
			if ( ! $updated ) {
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
			$text    = is_bool( $item ) ? ( $item ? 'true' : 'false' ) : (string) $item;
			if ( $numeric ) {
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnquotedComplexPlaceholder -- Numeric double requires unquoted %.17f for IEEE 754 precision.
				$rows[] = $wpdb->prepare( '(%d,%d,%s,%d,%s,%.17f)', $id, $db_id, $key, $slot++, $text, (float) $item );
			} else {
				$rows[] = $wpdb->prepare( '(%d,%d,%s,%d,%s,NULL)', $id, $db_id, $key, $slot++, $text );
			}
		}
		if ( $slot ) {
			$limits[] = $wpdb->prepare( 'WHEN %s THEN %d', $key, $slot );
		}
	}
	// Replace all live slots together before pruning stale values. Deleting
	// first would temporarily remove the record from every concurrent query.
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Table derives from $wpdb->prefix and each tuple in $rows is prepared above.
	if ( false === $wpdb->query( "REPLACE INTO $table (record_id,db_id,field_key,slot,text_value,num_value) VALUES " . implode( ',', $rows ) ) ) {
		return false;
	}
	$case = 'CASE field_key ' . implode( ' ', $limits ) . ' ELSE 0 END';
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- CASE branches in $case are individually prepared above.
	return false !== $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE record_id=%d AND slot >= $case", $table, $id ) );
}
