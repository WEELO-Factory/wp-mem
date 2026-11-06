<?php
/**
 * The dream unit table through wpdb. Claims are one INSERT IGNORE or one
 * guarded UPDATE, each atomic on MySQL, MariaDB and SQLite.
 *
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem\Store;

use WpMem\Model;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders

final class WpdbUnitStore implements UnitStore {

	public function claim( string $stage, int $capture_id, string $day, int $first_line, int $last_line, int $lease_seconds, bool $reclaim_done = false ): ?array {
		global $wpdb;
		$table   = Schema::units();
		$space   = Model::DEFAULT_SPACE;
		$now     = gmdate( 'Y-m-d H:i:s' );
		$expires = gmdate( 'Y-m-d H:i:s', time() + $lease_seconds );
		$token   = bin2hex( random_bytes( 16 ) );

		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$table} (stage, space, capture_id, day, first_line, last_line, status, lease_token, lease_expires_gmt, attempts, started_gmt) VALUES (%s, %s, %d, %s, %d, %d, 'started', %s, %s, 1, %s)",
				$stage,
				$space,
				$capture_id,
				$day,
				$first_line,
				$last_line,
				$token,
				$expires,
				$now
			)
		);
		if ( 1 !== (int) $inserted ) {
			$takeover = $reclaim_done ? "status IN ('failed','reset','done')" : "status IN ('failed','reset')";
			$updated  = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET status = 'started', lease_token = %s, lease_expires_gmt = %s, attempts = attempts + 1, last_line = %d, error = NULL, started_gmt = %s, finished_gmt = NULL
					WHERE stage = %s AND space = %s AND capture_id = %d AND day = %s AND first_line = %d
					AND ( {$takeover} OR ( status = 'started' AND lease_expires_gmt < %s ) )",
					$token,
					$expires,
					$last_line,
					$now,
					$stage,
					$space,
					$capture_id,
					$day,
					$first_line,
					$now
				)
			);
			if ( 1 !== (int) $updated ) {
				return null;
			}
		}
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE stage = %s AND space = %s AND capture_id = %d AND day = %s AND first_line = %d AND lease_token = %s", $stage, $space, $capture_id, $day, $first_line, $token ),
			ARRAY_A
		);
		return is_array( $row ) ? self::typed( $row ) : null;
	}

	public function update( int $id, string $token, array $fields ): bool {
		global $wpdb;
		return false !== $wpdb->update(
			Schema::units(),
			$fields,
			array(
				'id'          => $id,
				'lease_token' => $token,
			)
		);
	}

	public function finish( int $id, string $token, array $fields ): bool {
		global $wpdb;
		$fields['finished_gmt'] = gmdate( 'Y-m-d H:i:s' );
		$fields['lease_token']  = '';
		return 1 === (int) $wpdb->update(
			Schema::units(),
			$fields,
			array(
				'id'          => $id,
				'lease_token' => $token,
			)
		);
	}

	public function digested_by_capture(): array {
		global $wpdb;
		$table  = Schema::units();
		$result = array();
		foreach ( (array) $wpdb->get_results( "SELECT capture_id, MAX(last_line) AS digested FROM {$table} WHERE stage = 'extract' AND status IN ('done','skipped') GROUP BY capture_id", ARRAY_A ) as $row ) {
			$result[ (int) $row['capture_id'] ] = (int) $row['digested'];
		}
		return $result;
	}

	public function reset_capture( int $capture_id ): array {
		global $wpdb;
		$table = Schema::units();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE stage = 'extract' AND capture_id = %d AND status IN ('done','skipped','failed') ORDER BY first_line", $capture_id ), ARRAY_A );
		$rows  = array_map( array( self::class, 'typed' ), is_array( $rows ) ? $rows : array() );
		if ( array() !== $rows ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'reset', attempts = 0, changes = NULL, lease_token = '' WHERE stage = 'extract' AND capture_id = %d AND status IN ('done','skipped','failed')", $capture_id ) );
		}
		return $rows;
	}

	public function tokens_on( string $stage, string $day ): int {
		global $wpdb;
		$table = Schema::units();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(tokens_in) FROM {$table} WHERE stage = %s AND day = %s", $stage, $day ) );
	}

	public function recent( array $statuses, int $limit = 20 ): array {
		global $wpdb;
		$table = Schema::units();
		$in    = implode( ',', array_fill( 0, max( 1, count( $statuses ) ), '%s' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status IN ({$in}) ORDER BY id DESC LIMIT %d", ...array_merge( $statuses, array( $limit ) ) ), ARRAY_A );
		return array_map( array( self::class, 'typed' ), is_array( $rows ) ? $rows : array() );
	}

	public function counts(): array {
		global $wpdb;
		$table  = Schema::units();
		$counts = array();
		foreach ( (array) $wpdb->get_results( "SELECT stage, status, COUNT(*) AS row_count FROM {$table} GROUP BY stage, status", ARRAY_A ) as $row ) {
			$counts[ (string) $row['stage'] ][ (string) $row['status'] ] = (int) $row['row_count'];
		}
		return $counts;
	}

	public function spent_since( string $since_gmt ): array {
		global $wpdb;
		$table = Schema::units();
		$spent = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT stage, COUNT(*) AS units, SUM(tokens_in) AS tokens_in, SUM(tokens_out) AS tokens_out, SUM(cost_usd) AS cost, COUNT(cost_usd) AS priced FROM {$table} WHERE finished_gmt >= %s GROUP BY stage", $since_gmt ), ARRAY_A ) as $row ) {
			$spent[ (string) $row['stage'] ] = array(
				'units'      => (int) $row['units'],
				'tokens_in'  => (int) $row['tokens_in'],
				'tokens_out' => (int) $row['tokens_out'],
				'cost_usd'   => (int) $row['priced'] > 0 ? round( (float) $row['cost'], 4 ) : null,
			);
		}
		return $spent;
	}

	public function calibration(): array {
		global $wpdb;
		$table = Schema::units();
		$row   = (array) $wpdb->get_row( "SELECT COUNT(*) AS units, SUM(est_tokens) AS est_tokens, SUM(tokens_in) AS tokens_in, SUM(tokens_out) AS tokens_out FROM {$table} WHERE stage = 'extract' AND status = 'done' AND est_tokens > 0", ARRAY_A );
		return array(
			'units'      => (int) ( $row['units'] ?? 0 ),
			'est_tokens' => (int) ( $row['est_tokens'] ?? 0 ),
			'tokens_in'  => (int) ( $row['tokens_in'] ?? 0 ),
			'tokens_out' => (int) ( $row['tokens_out'] ?? 0 ),
		);
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private static function typed( array $row ): array {
		foreach ( array( 'id', 'capture_id', 'first_line', 'last_line', 'attempts', 'tokens_in', 'tokens_out', 'est_tokens' ) as $int ) {
			$row[ $int ] = (int) ( $row[ $int ] ?? 0 );
		}
		return $row;
	}
}
