<?php
/**
 * Canonical wp_postmeta compare-and-swap helpers.
 *
 * WordPress core `update_post_meta()` overwrites without comparing the previous
 * value, and `add_post_meta( ..., true )` uses a non-atomic `SELECT COUNT(*)`
 * plus `INSERT`. `wp_postmeta` also has no unique index on `(post_id, meta_key)`,
 * so concurrent first writes can create duplicate rows. These helpers CAS an
 * existing row with a conditional SQL `UPDATE` and serialize first-write
 * initialization through `includes/locks.php`.
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'wp_mem_lock_acquire' ) ) {
	require_once __DIR__ . '/locks.php';
}

/**
 * Return the optional unit-test postmeta backend.
 *
 * @return array<string, mixed>|null
 */
function wp_mem_meta_cas_test_backend() {
	if ( isset( $GLOBALS['wp_mem_meta_cas_test_backend'] ) && is_array( $GLOBALS['wp_mem_meta_cas_test_backend'] ) ) {
		return $GLOBALS['wp_mem_meta_cas_test_backend'];
	}
	return null;
}

/**
 * Install or clear the unit-test postmeta CAS backend.
 *
 * @param array<string, mixed>|null $backend Backend callbacks, or null to clear.
 * @return void
 */
function wp_mem_meta_cas_set_test_backend( $backend ) {
	if ( null === $backend ) {
		unset( $GLOBALS['wp_mem_meta_cas_test_backend'] );
		return;
	}
	$GLOBALS['wp_mem_meta_cas_test_backend'] = $backend;
}

/**
 * Whether `$wpdb` can run postmeta CAS statements.
 *
 * @return bool
 */
function wp_mem_meta_cas_wpdb_ready() {
	global $wpdb;
	return is_object( $wpdb )
		&& ! empty( $wpdb->postmeta )
		&& method_exists( $wpdb, 'prepare' )
		&& method_exists( $wpdb, 'query' )
		&& method_exists( $wpdb, 'get_results' );
}

/**
 * Build the per-row first-write lock key.
 *
 * @param int    $post_id  Post ID.
 * @param string $meta_key Meta key.
 * @return string
 */
function wp_mem_meta_cas_lock_key( $post_id, $meta_key ) {
	return 'wp_mem_meta_cas_' . (int) $post_id . '_' . md5( (string) $meta_key );
}

/**
 * Forget cached post meta after a direct write.
 *
 * @param int $post_id Post ID.
 * @return void
 */
function wp_mem_meta_cas_forget_cache( $post_id ) {
	if ( function_exists( 'wp_cache_delete' ) ) {
		wp_cache_delete( (int) $post_id, 'post_meta' );
	}
}

/**
 * Read every stored row for one post meta key.
 *
 * @param int    $post_id  Post ID.
 * @param string $meta_key Meta key.
 * @return list<array{meta_id: int, meta_value: string}>|null Stored rows, or null on failure.
 */
function wp_mem_meta_cas_read_rows( $post_id, $meta_key ) {
	$backend = wp_mem_meta_cas_test_backend();
	if ( is_array( $backend ) && isset( $backend['read'] ) && is_callable( $backend['read'] ) ) {
		$rows = call_user_func( $backend['read'], (int) $post_id, (string) $meta_key );
		if ( ! is_array( $rows ) ) {
			return null;
		}
		$normalized = array();
		foreach ( array_values( $rows ) as $index => $row ) {
			if ( is_array( $row ) && array_key_exists( 'meta_value', $row ) ) {
				$normalized[] = array(
					'meta_id'    => isset( $row['meta_id'] ) ? (int) $row['meta_id'] : ( $index + 1 ),
					'meta_value' => null === $row['meta_value'] ? '' : (string) $row['meta_value'],
				);
			} else {
				$normalized[] = array(
					'meta_id'    => $index + 1,
					'meta_value' => (string) $row,
				);
			}
		}
		return $normalized;
	}

	if ( ! wp_mem_meta_cas_wpdb_ready() ) {
		return null;
	}

	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- CAS must observe committed rows, including duplicates.
	$results = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s",
			(int) $post_id,
			(string) $meta_key
		)
	);

	if ( ! is_array( $results ) || ( isset( $wpdb->last_error ) && '' !== (string) $wpdb->last_error ) ) {
		return null;
	}

	$rows = array();
	foreach ( $results as $row ) {
		if ( is_object( $row ) && isset( $row->meta_id ) && property_exists( $row, 'meta_value' ) ) {
			$rows[] = array(
				'meta_id'    => (int) $row->meta_id,
				'meta_value' => null === $row->meta_value ? '' : (string) $row->meta_value,
			);
		} elseif ( is_array( $row ) && isset( $row['meta_id'] ) && array_key_exists( 'meta_value', $row ) ) {
			$rows[] = array(
				'meta_id'    => (int) $row['meta_id'],
				'meta_value' => null === $row['meta_value'] ? '' : (string) $row['meta_value'],
			);
		}
	}

	return $rows;
}

/**
 * Insert the first postmeta row for a key.
 *
 * @param int    $post_id  Post ID.
 * @param string $meta_key Meta key.
 * @param string $value    Raw meta value.
 * @return bool
 */
function wp_mem_meta_cas_insert_row( $post_id, $meta_key, $value ) {
	$backend = wp_mem_meta_cas_test_backend();
	if ( is_array( $backend ) && isset( $backend['insert'] ) && is_callable( $backend['insert'] ) ) {
		return (bool) call_user_func( $backend['insert'], (int) $post_id, (string) $meta_key, (string) $value );
	}

	if ( ! wp_mem_meta_cas_wpdb_ready() ) {
		return false;
	}

	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- First-write insert is serialized by the canonical option lock.
	$inserted = $wpdb->query(
		$wpdb->prepare(
			"INSERT INTO {$wpdb->postmeta} ( post_id, meta_key, meta_value ) VALUES ( %d, %s, %s )",
			(int) $post_id,
			(string) $meta_key,
			(string) $value
		)
	);
	wp_mem_meta_cas_forget_cache( $post_id );

	return 1 === (int) $inserted;
}

/**
 * Delete one postmeta row created by a lost first-write race.
 *
 * @param int    $post_id  Post ID.
 * @param string $meta_key Meta key.
 * @param int    $meta_id  Exact row ID to delete.
 * @return bool
 */
function wp_mem_meta_cas_delete_row( $post_id, $meta_key, $meta_id ) {
	$backend = wp_mem_meta_cas_test_backend();
	if ( is_array( $backend ) && isset( $backend['delete'] ) && is_callable( $backend['delete'] ) ) {
		return (bool) call_user_func( $backend['delete'], (int) $post_id, (string) $meta_key, (int) $meta_id );
	}

	if ( ! wp_mem_meta_cas_wpdb_ready() || (int) $meta_id <= 0 ) {
		return false;
	}

	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Remove only the duplicate row inserted by this request.
	$deleted = $wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->postmeta} WHERE meta_id = %d AND post_id = %d AND meta_key = %s",
			(int) $meta_id,
			(int) $post_id,
			(string) $meta_key
		)
	);
	wp_mem_meta_cas_forget_cache( $post_id );

	return 1 === (int) $deleted;
}

/**
 * Keep the earliest first-write row and drop a later duplicate from this request.
 *
 * @param int    $post_id  Post ID.
 * @param string $meta_key Meta key.
 * @param string $next     Value this request inserted.
 * @param int    $meta_id  Row ID inserted by this request.
 * @return bool
 */
function wp_mem_meta_cas_confirm_first_write( $post_id, $meta_key, $next, $meta_id ) {
	$rows = wp_mem_meta_cas_read_rows( $post_id, $meta_key );
	if ( ! is_array( $rows ) || empty( $rows ) ) {
		return false;
	}

	$winner_id = (int) $rows[0]['meta_id'];
	foreach ( $rows as $row ) {
		$winner_id = min( $winner_id, (int) $row['meta_id'] );
	}

	$ours = false;
	foreach ( $rows as $row ) {
		if ( (int) $row['meta_id'] === (int) $meta_id ) {
			$ours = true;
			break;
		}
	}
	if ( ! $ours ) {
		return false;
	}

	if ( (int) $meta_id !== $winner_id ) {
		wp_mem_meta_cas_delete_row( $post_id, $meta_key, $meta_id );
		return false;
	}

	foreach ( $rows as $row ) {
		if ( (int) $row['meta_id'] !== (int) $meta_id ) {
			wp_mem_meta_cas_delete_row( $post_id, $meta_key, (int) $row['meta_id'] );
		}
	}

	$fresh = wp_mem_meta_cas_read_rows( $post_id, $meta_key );
	return is_array( $fresh )
		&& 1 === count( $fresh )
		&& (int) $fresh[0]['meta_id'] === (int) $meta_id
		&& (string) $fresh[0]['meta_value'] === (string) $next;
}

/**
 * Compare-and-swap one existing postmeta row.
 *
 * @param int    $post_id  Post ID.
 * @param string $meta_key Meta key.
 * @param string $expected Exact current raw meta value.
 * @param string $next     Replacement raw meta value.
 * @param int    $meta_id  Exact row ID to update.
 * @return bool
 */
function wp_mem_meta_cas_update_row( $post_id, $meta_key, $expected, $next, $meta_id = 0 ) {
	$backend = wp_mem_meta_cas_test_backend();
	if ( is_array( $backend ) && isset( $backend['cas'] ) && is_callable( $backend['cas'] ) ) {
		return (bool) call_user_func( $backend['cas'], (int) $post_id, (string) $meta_key, (string) $expected, (string) $next );
	}

	if ( ! wp_mem_meta_cas_wpdb_ready() || (int) $meta_id <= 0 ) {
		return false;
	}

	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Byte-exact compare-and-swap on one meta_id.
	$updated = $wpdb->query(
		$wpdb->prepare(
			"UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE meta_id = %d AND ( HEX(meta_value) = %s OR ( meta_value IS NULL AND %s = %s ) )",
			(string) $next,
			(int) $meta_id,
			strtoupper( bin2hex( (string) $expected ) ),
			(string) $expected,
			''
		)
	);
	wp_mem_meta_cas_forget_cache( $post_id );

	if ( 1 === (int) $updated ) {
		return true;
	}

	// MySQL reports 0 changed rows when `$expected === $next` and the WHERE matched.
	// A lost race must stay a failure even if another writer already stored `$next`.
	if ( (string) $expected !== (string) $next ) {
		return false;
	}

	$fresh = wp_mem_meta_cas_read_rows( $post_id, $meta_key );
	return is_array( $fresh )
		&& 1 === count( $fresh )
		&& (int) $fresh[0]['meta_id'] === (int) $meta_id
		&& (string) $fresh[0]['meta_value'] === (string) $expected;
}

/**
 * Compare-and-swap a raw postmeta blob.
 *
 * Pass `null` as `$expected` to mean the row must be absent. First writes take
 * the canonical option lock so two concurrent initializers cannot insert
 * duplicate `wp_postmeta` rows.
 *
 * @param int         $post_id  Post ID.
 * @param string      $meta_key Meta key.
 * @param string|null $expected Expected raw value, or null when the row must be absent.
 * @param string      $next     Replacement raw value.
 * @return bool
 */
function wp_mem_meta_cas_blob( $post_id, $meta_key, $expected, $next ) {
	$post_id  = (int) $post_id;
	$meta_key = (string) $meta_key;
	$next     = (string) $next;

	if ( $post_id <= 0 || '' === $meta_key ) {
		return false;
	}

	if ( ! wp_mem_meta_cas_test_backend() && ! wp_mem_meta_cas_wpdb_ready() ) {
		return false;
	}

	$rows = wp_mem_meta_cas_read_rows( $post_id, $meta_key );
	if ( null === $rows ) {
		return false;
	}
	if ( count( $rows ) > 1 ) {
		return false;
	}

	if ( 1 === count( $rows ) ) {
		if ( null === $expected || (string) $rows[0]['meta_value'] !== (string) $expected ) {
			return false;
		}
		return wp_mem_meta_cas_update_row( $post_id, $meta_key, (string) $expected, $next, (int) $rows[0]['meta_id'] );
	}

	if ( null !== $expected ) {
		return false;
	}

	$lock_key = wp_mem_meta_cas_lock_key( $post_id, $meta_key );
	$handle   = wp_mem_lock_acquire(
		$lock_key,
		array(
			'ttl'     => 15,
			'wait_ms' => 250,
		)
	);
	if ( false === $handle ) {
		return false;
	}

	try {
		$renewed = wp_mem_lock_renew( $handle, array( 'ttl' => 15 ) );
		if ( false === $renewed || ! wp_mem_lock_owns( $renewed ) ) {
			return false;
		}
		$handle = $renewed;

		$fresh = wp_mem_meta_cas_read_rows( $post_id, $meta_key );
		if ( null === $fresh || count( $fresh ) > 0 ) {
			return false;
		}
		if ( ! wp_mem_lock_owns( $handle ) ) {
			return false;
		}
		if ( ! wp_mem_meta_cas_insert_row( $post_id, $meta_key, $next ) ) {
			return false;
		}

		$backend = wp_mem_meta_cas_test_backend();
		$meta_id = 0;
		if ( ! ( is_array( $backend ) && isset( $backend['insert'] ) && is_callable( $backend['insert'] ) ) ) {
			global $wpdb;
			$meta_id = ( is_object( $wpdb ) && isset( $wpdb->insert_id ) ) ? (int) $wpdb->insert_id : 0;
		}
		if ( $meta_id <= 0 ) {
			$written = wp_mem_meta_cas_read_rows( $post_id, $meta_key );
			if ( ! is_array( $written ) || empty( $written ) ) {
				return false;
			}
			foreach ( $written as $row ) {
				$meta_id = max( $meta_id, (int) $row['meta_id'] );
			}
		}

		return wp_mem_meta_cas_confirm_first_write( $post_id, $meta_key, $next, $meta_id );
	} finally {
		wp_mem_lock_release( $handle );
	}
}

/**
 * Compare-and-swap an integer postmeta value.
 *
 * Pass `null` as `$expected` to initialize a missing row.
 *
 * @param int      $post_id  Post ID.
 * @param string   $meta_key Meta key.
 * @param int|null $expected Expected integer, or null when the row must be absent.
 * @param int      $next     Replacement integer.
 * @return bool
 */
function wp_mem_meta_cas_int( $post_id, $meta_key, $expected, $next ) {
	$next_blob = (string) (int) $next;
	if ( null === $expected ) {
		return wp_mem_meta_cas_blob( $post_id, $meta_key, null, $next_blob );
	}

	$rows = wp_mem_meta_cas_read_rows( (int) $post_id, (string) $meta_key );
	if ( null === $rows || 1 !== count( $rows ) ) {
		return false;
	}
	if ( (string) $rows[0]['meta_value'] !== (string) (int) $expected ) {
		return false;
	}

	return wp_mem_meta_cas_blob( $post_id, $meta_key, (string) $rows[0]['meta_value'], $next_blob );
}
