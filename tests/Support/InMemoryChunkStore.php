<?php
/**
 * The chunk store contract over an array, for unit tests.
 *
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem\Tests\Support;

use WpMem\Store\ChunkStore;

final class InMemoryChunkStore implements ChunkStore {

	/** @var array<int, array<string, mixed>> id => row, texts kept in `text` */
	public array $rows = array();

	private int $next_id = 1;

	public function insert( array $row, ?string $text = null ): int {
		$id = $this->next_id++;
		$this->rows[ $id ] = array( 'id' => $id ) + $row + array(
			'status'       => 'stored',
			'source'       => '',
			'sha256'       => '',
			'bytes'        => 0,
			'stored_bytes' => null === $text ? 0 : strlen( (string) gzencode( $text ) ),
			'redactions'   => 0,
			'attempts'     => 1,
			'first_gmt'    => null,
			'last_gmt'     => null,
			'reason'       => '',
			'uploader'     => 0,
		);
		$this->rows[ $id ]['text'] = $text;
		return $id;
	}

	public function update( int $id, array $fields ): void {
		$this->rows[ $id ] = $fields + $this->rows[ $id ];
	}

	public function held_through( int $capture_id ): int {
		$held = 0;
		foreach ( $this->rows as $row ) {
			if ( $capture_id === $row['capture_id'] && in_array( $row['status'], self::HELD, true ) ) {
				$held = max( $held, (int) $row['last_line'] );
			}
		}
		return $held;
	}

	public function next_seq( int $capture_id ): int {
		$seq = 0;
		foreach ( $this->rows as $row ) {
			if ( $capture_id === $row['capture_id'] ) {
				$seq = max( $seq, (int) $row['seq'] );
			}
		}
		return $seq + 1;
	}

	public function find_range( int $capture_id, int $first_line, int $last_line, array $statuses ): array {
		return array_values(
			array_filter(
				$this->without_text(),
				static fn ( array $row ): bool => $capture_id === $row['capture_id'] && $first_line === $row['first_line'] && $last_line === $row['last_line'] && in_array( $row['status'], $statuses, true )
			)
		);
	}

	public function rows( int $capture_id, array $statuses, int $from_line = 0, bool $newest_first = false ): array {
		$rows = array_values(
			array_filter(
				$this->without_text(),
				static fn ( array $row ): bool => $capture_id === $row['capture_id'] && $row['last_line'] >= $from_line && in_array( $row['status'], $statuses, true )
			)
		);
		usort( $rows, static fn ( array $a, array $b ): int => array( $a['first_line'], $a['seq'] ) <=> array( $b['first_line'], $b['seq'] ) );
		return $newest_first ? array_reverse( $rows ) : $rows;
	}

	public function text( int $id ): ?string {
		return $this->rows[ $id ]['text'] ?? null;
	}

	public function held_by_capture(): array {
		$held = array();
		foreach ( $this->rows as $row ) {
			if ( in_array( $row['status'], self::HELD, true ) ) {
				$held[ $row['capture_id'] ] = max( $held[ $row['capture_id'] ] ?? 0, (int) $row['last_line'] );
			}
		}
		return $held;
	}

	public function totals(): array {
		$totals = array();
		foreach ( $this->rows as $row ) {
			$status            = (string) $row['status'];
			$totals[ $status ] ??= array(
				'rows'         => 0,
				'bytes'        => 0,
				'stored_bytes' => 0,
				'redactions'   => 0,
			);
			++$totals[ $status ]['rows'];
			$totals[ $status ]['bytes']        += (int) $row['bytes'];
			$totals[ $status ]['stored_bytes'] += (int) $row['stored_bytes'];
			$totals[ $status ]['redactions']   += (int) ( $row['redactions'] ?? 0 );
		}
		return $totals;
	}

	public function stored_bytes_since( string $since_gmt ): int {
		$sum = 0;
		foreach ( $this->rows as $row ) {
			if ( (string) $row['created_gmt'] >= $since_gmt ) {
				$sum += (int) $row['stored_bytes'];
			}
		}
		return $sum;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function without_text(): array {
		return array_values(
			array_map(
				static function ( array $row ): array {
					unset( $row['text'] );
					return $row;
				},
				$this->rows
			)
		);
	}
}
