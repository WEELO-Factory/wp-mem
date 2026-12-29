<?php
/**
 * Canonical wp_options lease locks for wp-mem.
 *
 * WordPress core has no cross-request mutex. `add_option()` can overwrite a
 * concurrent winner after a cache miss, and `wp_cache_add()` is process-local
 * without a persistent object cache. This file stores one lease row per lock
 * key in `wp_options`, whose `UNIQUE (option_name)` index makes the first
 * insert atomic on both MySQL and SQLite. Expired or malformed rows are
 * replaced with a compare-and-swap `UPDATE` on the exact stored value.
 *
 * Canonical option value: `<expires_unix>:<32-hex token>`.
 *
 * @package wp-mem
 */

defined( 'ABSPATH' ) || exit;

/**
 * Return the request-local held-lock map.
 *
 * Each entry is `[ 'token' => string, 'hold' => string, 'depth' => int, 'handle' => array ]`.
 * `hold` stays stable across renewal so an outer handle can still release.
 *
 * @return array<string, array{token: string, hold: string, depth: int, handle: array<string, mixed>}>
 */
function &wp_mem_lock_held_map() {
	static $held = array();
	return $held;
}

/**
 * Return the optional unit-test storage backend.
 *
 * Production never installs a backend. Tests may inject one explicitly through
 * `wp_mem_lock_set_test_backend()`.
 *
 * @return array<string, mixed>|null
 */
function wp_mem_lock_test_backend(): ?array {
	if ( isset( $GLOBALS['wp_mem_lock_test_backend'] ) && is_array( $GLOBALS['wp_mem_lock_test_backend'] ) ) {
		return $GLOBALS['wp_mem_lock_test_backend'];
	}
	return null;
}

/**
 * Install or clear the unit-test lock storage backend.
 *
 * @param array<string, mixed>|null $backend Backend callbacks, or null to clear.
 */
function wp_mem_lock_set_test_backend( ?array $backend ): void {
	if ( null === $backend ) {
		unset( $GLOBALS['wp_mem_lock_test_backend'] );
		return;
	}
	$GLOBALS['wp_mem_lock_test_backend'] = $backend;
}

/**
 * Whether `$wpdb` can run the atomic lock statements.
 */
function wp_mem_lock_wpdb_ready(): bool {
	global $wpdb;
	return is_object( $wpdb )
		&& ! empty( $wpdb->options )
		&& method_exists( $wpdb, 'prepare' )
		&& method_exists( $wpdb, 'query' )
		&& method_exists( $wpdb, 'get_var' );
}

/**
 * Drop cached option values after a direct lock write.
 *
 * @param string $key Lock option name.
 */
function wp_mem_lock_forget_cache( string $key ): void {
	if ( function_exists( 'wp_cache_delete' ) ) {
		wp_cache_delete( $key, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}
}

/**
 * Read a lock option directly from storage.
 *
 * @param string $key Lock option name.
 * @return string|null Stored value, empty string when absent, or null on failure.
 */
function wp_mem_lock_read_value( string $key ): ?string {
	$backend = wp_mem_lock_test_backend();
	if ( is_array( $backend ) && isset( $backend['read'] ) && is_callable( $backend['read'] ) ) {
		$raw = call_user_func( $backend['read'], $key );
		if ( null === $raw || false === $raw ) {
			return '';
		}
		return is_string( $raw ) ? $raw : ( is_numeric( $raw ) ? (string) $raw : '' );
	}

	if ( ! wp_mem_lock_wpdb_ready() ) {
		return null;
	}

	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock ownership must bypass the options cache.
	$raw = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
			$key
		)
	);

	if ( null === $raw ) {
		return '';
	}

	return is_string( $raw ) ? $raw : ( is_numeric( $raw ) ? (string) $raw : '' );
}

/**
 * Insert a lock row only when the option name is absent.
 *
 * @param string $key   Lock option name.
 * @param string $value Canonical lock value.
 * @return int 1 when inserted, 0 when the row already exists, -1 on failure.
 */
function wp_mem_lock_insert_row( string $key, string $value ): int {
	$backend = wp_mem_lock_test_backend();
	if ( is_array( $backend ) && isset( $backend['insert'] ) && is_callable( $backend['insert'] ) ) {
		$result = call_user_func( $backend['insert'], $key, $value );
		if ( true === $result || 1 === $result ) {
			return 1;
		}
		if ( false === $result || 0 === $result ) {
			return 0;
		}
		return -1;
	}

	if ( ! wp_mem_lock_wpdb_ready() ) {
		return -1;
	}

	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic UNIQUE(option_name) insert; add_option() can overwrite a concurrent winner.
	$inserted = $wpdb->query(
		$wpdb->prepare(
			"INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, %s )",
			$key,
			$value,
			'off'
		)
	);
	wp_mem_lock_forget_cache( $key );

	if ( false === $inserted ) {
		return -1;
	}

	return 1 === (int) $inserted ? 1 : 0;
}

/**
 * Replace a lock row only when the stored value still matches.
 *
 * @param string $key      Lock option name.
 * @param string $expected Exact current option value.
 * @param string $next     Replacement option value.
 */
function wp_mem_lock_cas_row( string $key, string $expected, string $next ): bool {
	$backend = wp_mem_lock_test_backend();
	if ( is_array( $backend ) && isset( $backend['cas'] ) && is_callable( $backend['cas'] ) ) {
		return (bool) call_user_func( $backend['cas'], $key, $expected, $next );
	}

	if ( ! wp_mem_lock_wpdb_ready() ) {
		return false;
	}

	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare-and-swap lease takeover or renewal.
	$updated = $wpdb->query(
		$wpdb->prepare(
			"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND ( option_value = %s OR ( option_value IS NULL AND %s = %s ) )",
			$next,
			$key,
			$expected,
			$expected,
			''
		)
	);
	wp_mem_lock_forget_cache( $key );

	return 1 === (int) $updated;
}

/**
 * Delete a lock row only when this request still owns the stored value.
 *
 * @param string $key      Lock option name.
 * @param string $expected Exact current option value.
 */
function wp_mem_lock_delete_row( string $key, string $expected ): bool {
	$backend = wp_mem_lock_test_backend();
	if ( is_array( $backend ) && isset( $backend['delete'] ) && is_callable( $backend['delete'] ) ) {
		return (bool) call_user_func( $backend['delete'], $key, $expected );
	}

	if ( ! wp_mem_lock_wpdb_ready() ) {
		return false;
	}

	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Token-checked lock release.
	$deleted = $wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
			$key,
			$expected
		)
	);
	wp_mem_lock_forget_cache( $key );

	return 1 === (int) $deleted;
}

/**
 * Parse a stored lock option value.
 *
 * Canonical values are `<expires_unix>:<32-hex>`. Legacy live-edit rows used
 * `<acquired_unix>:<32-hex>` or a bare Unix timestamp. Empty strings, timestamp
 * `0`, and other unparseable values are malformed.
 *
 * @param mixed $value Stored option value.
 * @return array{expires: int, acquired: int, token: string, format: string}
 */
function wp_mem_lock_parse_value( mixed $value ): array {
	if ( is_int( $value ) || is_float( $value ) ) {
		$value = (string) (int) $value;
	}
	if ( ! is_string( $value ) || '' === $value ) {
		return array(
			'expires'  => 0,
			'acquired' => 0,
			'token'    => '',
			'format'   => 'malformed',
		);
	}

	if ( preg_match( '/^(\d+):([a-f0-9]{32})$/D', $value, $matches ) ) {
		$stamp = (int) $matches[1];
		return array(
			'expires'  => $stamp,
			'acquired' => $stamp,
			'token'    => $matches[2],
			'format'   => $stamp > 0 ? 'token' : 'malformed',
		);
	}

	if ( preg_match( '/^\d+$/D', $value ) ) {
		$stamp = (int) $value;
		return array(
			'expires'  => $stamp,
			'acquired' => $stamp,
			'token'    => '',
			'format'   => $stamp > 0 ? 'legacy_numeric' : 'malformed',
		);
	}

	return array(
		'expires'  => 0,
		'acquired' => 0,
		'token'    => '',
		'format'   => 'malformed',
	);
}

/**
 * Whether a stored lock row can be taken over at `$now`.
 *
 * Canonical leases expire at the stored timestamp. Legacy acquired timestamps
 * remain held until that time plus `$ttl`. Because the two token formats share
 * the same shape, a timestamp still inside the legacy TTL window is treated as
 * held so an upgrade cannot steal a live writer. Malformed rows, including
 * timestamp `0`, are immediately reclaimable.
 *
 * @param string $value Stored option value.
 * @param int    $now   Current Unix timestamp.
 * @param int    $ttl   Lease TTL in seconds.
 */
function wp_mem_lock_is_reclaimable( string $value, int $now, int $ttl = 60 ): bool {
	$parsed = wp_mem_lock_parse_value( $value );
	$now    = (int) $now;
	$ttl    = max( 1, (int) $ttl );

	if ( 'malformed' === $parsed['format'] ) {
		return true;
	}

	if ( 'legacy_numeric' === $parsed['format'] ) {
		return $parsed['acquired'] < ( $now - $ttl );
	}

	if ( $parsed['expires'] >= $now ) {
		return false;
	}

	// Same `timestamp:token` shape as the previous acquired-time locks.
	return $parsed['acquired'] < ( $now - $ttl );
}

/**
 * Normalize lock acquisition options.
 *
 * @param array<string, mixed> $opts Caller options.
 * @return array{ttl: int, wait_ms: int, retry_ms: int, reentrant: bool, now: int}
 */
function wp_mem_lock_normalize_opts( array $opts ): array {
	$ttl      = isset( $opts['ttl'] ) ? (int) $opts['ttl'] : 60;
	$wait_ms  = isset( $opts['wait_ms'] ) ? (int) $opts['wait_ms'] : 0;
	$retry_ms = isset( $opts['retry_ms'] ) ? (int) $opts['retry_ms'] : 50;
	$now      = isset( $opts['now'] ) ? (int) $opts['now'] : time();

	if ( $ttl < 1 ) {
		$ttl = 1;
	}
	if ( $wait_ms < 0 ) {
		$wait_ms = 0;
	}
	if ( $retry_ms < 1 ) {
		$retry_ms = 1;
	}

	return array(
		'ttl'       => $ttl,
		'wait_ms'   => $wait_ms,
		'retry_ms'  => $retry_ms,
		'reentrant' => ! empty( $opts['reentrant'] ),
		'now'       => $now,
	);
}

/**
 * Build a lock handle array.
 *
 * @param string $key     Lock option name.
 * @param string $token   Current ownership token.
 * @param string $value   Canonical stored value.
 * @param int    $expires Lease expiry Unix timestamp.
 * @param int    $ttl     Lease TTL in seconds.
 * @param int    $depth   Reentrant hold depth.
 * @param string $hold    Stable hold ID for this acquisition.
 * @return array{key: string, token: string, hold: string, value: string, expires: int, ttl: int, depth: int}
 */
function wp_mem_lock_make_handle( string $key, string $token, string $value, int $expires, int $ttl, int $depth, string $hold = '' ): array {
	$token = (string) $token;
	$hold  = '' !== (string) $hold ? (string) $hold : $token;
	return array(
		'key'     => (string) $key,
		'token'   => $token,
		'hold'    => $hold,
		'value'   => (string) $value,
		'expires' => (int) $expires,
		'ttl'     => (int) $ttl,
		'depth'   => (int) $depth,
	);
}

/**
 * Stable hold ID for a lock handle.
 *
 * @param array<string, mixed> $handle Lock handle.
 */
function wp_mem_lock_handle_hold( array $handle ): string {
	if ( ! empty( $handle['hold'] ) ) {
		return (string) $handle['hold'];
	}
	return ! empty( $handle['token'] ) ? (string) $handle['token'] : '';
}

/**
 * Create a fresh canonical lock value.
 *
 * @param int $now Current Unix timestamp.
 * @param int $ttl Lease TTL in seconds.
 * @return array{token: string, value: string, expires: int}
 */
function wp_mem_lock_fresh_value( int $now, int $ttl ): array {
	$token   = bin2hex( random_bytes( 16 ) );
	$expires = (int) $now + (int) $ttl;
	return array(
		'token'   => $token,
		'value'   => $expires . ':' . $token,
		'expires' => $expires,
	);
}

/**
 * Register shutdown cleanup for locks still held by this request.
 */
function wp_mem_lock_register_shutdown(): void {
	static $registered = false;
	if ( $registered ) {
		return;
	}
	$registered = true;

	if ( function_exists( 'add_action' ) ) {
		add_action( 'shutdown', 'wp_mem_lock_shutdown_cleanup', 0 );
		return;
	}

	register_shutdown_function( 'wp_mem_lock_shutdown_cleanup' );
}

/**
 * Release every lock still recorded in the request-local map.
 */
function wp_mem_lock_shutdown_cleanup(): void {
	$held = &wp_mem_lock_held_map();
	foreach ( $held as $key => $entry ) {
		if ( ! empty( $entry['handle']['value'] ) ) {
			wp_mem_lock_delete_row( $key, (string) $entry['handle']['value'] );
		}
		unset( $held[ $key ] );
	}
}

/**
 * Attempt one non-blocking acquisition of `$key`.
 *
 * @param string               $key  Lock option name.
 * @param array<string, mixed> $opts Normalized options.
 * @return array<string, mixed>|false
 */
function wp_mem_lock_try_acquire( string $key, array $opts ): array|bool {
	$held = &wp_mem_lock_held_map();

	if ( $opts['reentrant'] && isset( $held[ $key ] ) ) {
		$current = wp_mem_lock_read_value( $key );
		if ( is_string( $current ) && $current === $held[ $key ]['handle']['value'] ) {
			++$held[ $key ]['depth'];
			$held[ $key ]['handle']['depth'] = $held[ $key ]['depth'];
			return $held[ $key ]['handle'];
		}
		unset( $held[ $key ] );
	}

	if ( ! wp_mem_lock_test_backend() && ! wp_mem_lock_wpdb_ready() ) {
		return false;
	}

	$fresh    = wp_mem_lock_fresh_value( $opts['now'], $opts['ttl'] );
	$inserted = wp_mem_lock_insert_row( $key, $fresh['value'] );
	if ( 1 === $inserted ) {
		$handle       = wp_mem_lock_make_handle( $key, $fresh['token'], $fresh['value'], $fresh['expires'], $opts['ttl'], 1, $fresh['token'] );
		$held[ $key ] = array(
			'token'  => $fresh['token'],
			'hold'   => $fresh['token'],
			'depth'  => 1,
			'handle' => $handle,
		);
		wp_mem_lock_register_shutdown();
		return $handle;
	}
	if ( $inserted < 0 ) {
		return false;
	}

	$existing = wp_mem_lock_read_value( $key );
	if ( ! is_string( $existing ) ) {
		return false;
	}
	if ( '' !== $existing && ! wp_mem_lock_is_reclaimable( $existing, $opts['now'], $opts['ttl'] ) ) {
		return false;
	}
	if ( '' === $existing ) {
		$retry_insert = wp_mem_lock_insert_row( $key, $fresh['value'] );
		if ( 1 !== $retry_insert && ! wp_mem_lock_cas_row( $key, '', $fresh['value'] ) ) {
			return false;
		}
	} elseif ( ! wp_mem_lock_cas_row( $key, $existing, $fresh['value'] ) ) {
		return false;
	}

	$handle       = wp_mem_lock_make_handle( $key, $fresh['token'], $fresh['value'], $fresh['expires'], $opts['ttl'], 1, $fresh['token'] );
	$held[ $key ] = array(
		'token'  => $fresh['token'],
		'hold'   => $fresh['token'],
		'depth'  => 1,
		'handle' => $handle,
	);
	wp_mem_lock_register_shutdown();
	return $handle;
}

/**
 * Acquire a lease lock stored in `wp_options`.
 *
 * @param string               $key  Lock option name.
 * @param array<string, mixed> $opts {
 *     Optional. Acquisition options.
 *
 *     @type int  $ttl       Lease lifetime in seconds. Default 60.
 *     @type int  $wait_ms   Maximum wait for a busy lock. Default 0.
 *     @type int  $retry_ms  Delay between retries. Default 50.
 *     @type bool $reentrant Whether the same request may nest holds. Default false.
 *     @type int  $now       Unix timestamp override for tests.
 * }
 * @return array<string, mixed>|false Handle on success, false when busy or unavailable.
 */
function wp_mem_lock_acquire( string $key, array $opts = array() ): array|bool {
	$key = (string) $key;
	if ( '' === $key ) {
		return false;
	}

	$normalized = wp_mem_lock_normalize_opts( $opts );
	$deadline   = $normalized['wait_ms'] > 0 ? ( microtime( true ) + ( $normalized['wait_ms'] / 1000 ) ) : 0;

	do {
		$handle = wp_mem_lock_try_acquire( $key, $normalized );
		if ( false !== $handle ) {
			return $handle;
		}
		if ( $normalized['wait_ms'] <= 0 || microtime( true ) >= $deadline ) {
			return false;
		}
		usleep( $normalized['retry_ms'] * 1000 );
		if ( ! isset( $opts['now'] ) ) {
			$normalized['now'] = time();
		}
	} while ( true );
}

/**
 * Whether this request still owns the lock described by `$handle`.
 *
 * @param array<string, mixed> $handle Lock handle from `wp_mem_lock_acquire()`.
 */
function wp_mem_lock_owns( array $handle ): bool {
	if ( empty( $handle['key'] ) || empty( $handle['value'] ) || empty( $handle['token'] ) ) {
		return false;
	}

	$held = wp_mem_lock_held_map();
	$key  = (string) $handle['key'];
	if ( ! isset( $held[ $key ] ) || $held[ $key ]['token'] !== (string) $handle['token'] ) {
		return false;
	}

	$current = wp_mem_lock_read_value( $key );
	return is_string( $current ) && $current === (string) $handle['value'];
}

/**
 * Renew a held lock with a fresh token and TTL window.
 *
 * @param array<string, mixed> $handle Lock handle from `wp_mem_lock_acquire()`.
 * @param array<string, mixed> $opts   Optional `ttl` and `now` overrides.
 * @return array<string, mixed>|false Updated handle, or false if ownership was lost.
 */
function wp_mem_lock_renew( array $handle, array $opts = array() ): array|bool {
	if ( ! wp_mem_lock_owns( $handle ) ) {
		return false;
	}

	$key  = (string) $handle['key'];
	$ttl  = isset( $opts['ttl'] ) ? max( 1, (int) $opts['ttl'] ) : ( isset( $handle['ttl'] ) ? max( 1, (int) $handle['ttl'] ) : 60 );
	$now  = isset( $opts['now'] ) ? (int) $opts['now'] : time();
	$held = &wp_mem_lock_held_map();

	$fresh = wp_mem_lock_fresh_value( $now, $ttl );
	if ( ! wp_mem_lock_cas_row( $key, (string) $handle['value'], $fresh['value'] ) ) {
		unset( $held[ $key ] );
		return false;
	}

	$depth        = isset( $held[ $key ]['depth'] ) ? (int) $held[ $key ]['depth'] : 1;
	$hold         = isset( $held[ $key ]['hold'] ) ? (string) $held[ $key ]['hold'] : wp_mem_lock_handle_hold( $handle );
	$next         = wp_mem_lock_make_handle( $key, $fresh['token'], $fresh['value'], $fresh['expires'], $ttl, $depth, $hold );
	$held[ $key ] = array(
		'token'  => $fresh['token'],
		'hold'   => $hold,
		'depth'  => $depth,
		'handle' => $next,
	);

	return $next;
}

/**
 * Release a held lock, decrementing reentrant depth first.
 *
 * Inner releases never delete the outer hold. Renewal rotates the fencing
 * token but keeps the hold ID, so an outer handle can still release. A handle
 * from a lost or re-acquired hold is a no-op.
 *
 * @param array<string, mixed> $handle Lock handle from `wp_mem_lock_acquire()`.
 */
function wp_mem_lock_release( array $handle ): void {
	if ( empty( $handle['key'] ) ) {
		return;
	}

	$key  = (string) $handle['key'];
	$held = &wp_mem_lock_held_map();

	if ( isset( $held[ $key ] ) ) {
		$handle_hold = wp_mem_lock_handle_hold( $handle );
		if ( '' !== $handle_hold && $held[ $key ]['hold'] !== $handle_hold ) {
			return;
		}
		if ( $held[ $key ]['depth'] > 1 ) {
			--$held[ $key ]['depth'];
			$held[ $key ]['handle']['depth'] = $held[ $key ]['depth'];
			return;
		}
		$value = (string) $held[ $key ]['handle']['value'];
		wp_mem_lock_delete_row( $key, $value );
		unset( $held[ $key ] );
		return;
	}

	if ( ! empty( $handle['value'] ) ) {
		wp_mem_lock_delete_row( $key, (string) $handle['value'] );
	}
}

/**
 * Run `$fn` while holding one or more locks.
 *
 * Multiple keys are sorted lexicographically before acquisition so concurrent
 * callers cannot deadlock in AB/BA order. Already-held reentrant keys are not
 * acquired twice unless `$opts['reentrant']` is true.
 *
 * @param string|array<int, string> $keys Lock option name or names.
 * @param callable                  $fn   Critical section.
 * @param array<string, mixed>      $opts Acquisition options.
 * @return mixed|false Callback result, or false if any lock cannot be acquired.
 */
function wp_mem_with_lock( mixed $keys, callable $fn, array $opts = array() ): mixed {
	$list = is_array( $keys ) ? $keys : array( $keys );
	$normalized_keys = array();
	foreach ( $list as $key ) {
		$key = (string) $key;
		if ( '' !== $key ) {
			$normalized_keys[] = $key;
		}
	}
	$normalized_keys = array_values( array_unique( $normalized_keys ) );
	sort( $normalized_keys, SORT_STRING );

	if ( empty( $normalized_keys ) ) {
		return false;
	}

	$acquired = array();
	foreach ( $normalized_keys as $key ) {
		$handle = wp_mem_lock_acquire( $key, $opts );
		if ( false === $handle ) {
			for ( $i = count( $acquired ) - 1; $i >= 0; $i-- ) {
				wp_mem_lock_release( $acquired[ $i ] );
			}
			return false;
		}
		$acquired[] = $handle;
	}

	try {
		return $fn();
	} finally {
		for ( $i = count( $acquired ) - 1; $i >= 0; $i-- ) {
			wp_mem_lock_release( $acquired[ $i ] );
		}
	}
}
