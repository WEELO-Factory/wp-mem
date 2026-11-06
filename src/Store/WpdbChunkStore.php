<?php
/**
 * The chunk table through wpdb. Bodies are gzip, then base64 (see Schema).
 *
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem\Store;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders

final class WpdbChunkStore implements ChunkStore {

	private const COLUMNS = 'id, capture_id, seq, first_line, last_line, status, source, sha256, bytes, stored_bytes, redactions, attempts, first_gmt, last_gmt, reason, uploader, created_gmt';

	public function insert( array $row, ?string $text = null ): int {
		global $wpdb;
		if ( null !== $text ) {
			$body                = base64_encode( (string) gzencode( $text, 6 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			$row['body']         = $body;
			$row['stored_bytes'] = strlen( $body );
		}
		$wpdb->insert( Schema::chunks(), $row );
		return (int) $wpdb->insert_id;
	}

	public function update( int $id, array $fields ): void {
		global $wpdb;
		$wpdb->update( Schema::chunks(), $fields, array( 'id' => $id ) );
	}

	public function held_through( int $capture_id ): int {
		global $wpdb;
		$table = Schema::chunks();
		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT MAX(last_line) FROM {$table} WHERE capture_id = %d AND status IN ('stored','oversize')", $capture_id )
		);
	}

	public function next_seq( int $capture_id ): int {
		global $wpdb;
		$table = Schema::chunks();
		return 1 + (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(seq) FROM {$table} WHERE capture_id = %d", $capture_id ) );
	}

	public function find_range( int $capture_id, int $first_line, int $last_line, array $statuses ): array {
		global $wpdb;
		$table = Schema::chunks();
		$in    = self::placeholders( $statuses );
		$sql   = "SELECT " . self::COLUMNS . " FROM {$table} WHERE capture_id = %d AND first_line = %d AND last_line = %d AND status IN ({$in}) ORDER BY seq ASC";
		return self::rows_of( $wpdb->get_results( $wpdb->prepare( $sql, $capture_id, $first_line, $last_line, ...$statuses ), ARRAY_A ) );
	}

	public function rows( int $capture_id, array $statuses, int $from_line = 0, bool $newest_first = false ): array {
		global $wpdb;
		$table = Schema::chunks();
		$in    = self::placeholders( $statuses );
		$order = $newest_first ? 'DESC' : 'ASC';
		$sql   = "SELECT " . self::COLUMNS . " FROM {$table} WHERE capture_id = %d AND last_line >= %d AND status IN ({$in}) ORDER BY first_line {$order}, seq {$order}";
		return self::rows_of( $wpdb->get_results( $wpdb->prepare( $sql, $capture_id, $from_line, ...$statuses ), ARRAY_A ) );
	}

	public function text( int $id ): ?string {
		global $wpdb;
		$table = Schema::chunks();
		$body  = $wpdb->get_var( $wpdb->prepare( "SELECT body FROM {$table} WHERE id = %d", $id ) );
		if ( ! is_string( $body ) || '' === $body ) {
			return null;
		}
		$gzip = base64_decode( $body, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$text = false === $gzip ? false : gzdecode( $gzip );
		return false === $text ? null : $text;
	}

	public function held_by_capture(): array {
		global $wpdb;
		$table = Schema::chunks();
		$held  = array();
		foreach ( (array) $wpdb->get_results( "SELECT capture_id, MAX(last_line) AS held FROM {$table} WHERE status IN ('stored','oversize') GROUP BY capture_id", ARRAY_A ) as $row ) {
			$held[ (int) $row['capture_id'] ] = (int) $row['held'];
		}
		return $held;
	}

	public function totals(): array {
		global $wpdb;
		$table  = Schema::chunks();
		$totals = array();
		// The SQLite translation layer cannot parse some aliases (`bytes`, `stored`); these it can.
		foreach ( (array) $wpdb->get_results( "SELECT status, COUNT(*) AS row_count, SUM(bytes) AS raw_bytes, SUM(stored_bytes) AS gzip_bytes, SUM(redactions) AS redacted FROM {$table} GROUP BY status", ARRAY_A ) as $row ) {
			$totals[ (string) $row['status'] ] = array(
				'rows'         => (int) $row['row_count'],
				'bytes'        => (int) $row['raw_bytes'],
				'stored_bytes' => (int) $row['gzip_bytes'],
				'redactions'   => (int) $row['redacted'],
			);
		}
		return $totals;
	}

	public function stored_bytes_since( string $since_gmt ): int {
		global $wpdb;
		$table = Schema::chunks();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(stored_bytes) FROM {$table} WHERE created_gmt >= %s", $since_gmt ) );
	}

	/**
	 * @param list<string> $values
	 */
	private static function placeholders( array $values ): string {
		return implode( ',', array_fill( 0, max( 1, count( $values ) ), '%s' ) );
	}

	/**
	 * @param mixed $results
	 * @return list<array<string, mixed>>
	 */
	private static function rows_of( mixed $results ): array {
		$rows = array();
		foreach ( is_array( $results ) ? $results : array() as $row ) {
			foreach ( array( 'id', 'capture_id', 'seq', 'first_line', 'last_line', 'bytes', 'stored_bytes', 'redactions', 'attempts', 'uploader' ) as $int ) {
				$row[ $int ] = (int) $row[ $int ];
			}
			$rows[] = $row;
		}
		return $rows;
	}
}
