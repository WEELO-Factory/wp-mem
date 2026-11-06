<?php
/**
 * The unit store contract over an array, for unit tests. `$now` stands in
 * for the clock so lease expiry can be tested.
 *
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem\Tests\Support;

use WpMem\Store\UnitStore;

final class InMemoryUnitStore implements UnitStore {

	/** @var array<int, array<string, mixed>> */
	public array $rows = array();

	public int $now;

	private int $next_id = 1;

	public function __construct() {
		$this->now = time();
	}

	public function claim( string $stage, int $capture_id, string $day, int $first_line, int $last_line, int $lease_seconds, bool $reclaim_done = false ): ?array {
		$token = bin2hex( random_bytes( 16 ) );
		foreach ( $this->rows as $id => $row ) {
			if ( array( $stage, $capture_id, $day, $first_line ) !== array( $row['stage'], $row['capture_id'], $row['day'], $row['first_line'] ) ) {
				continue;
			}
			$expired = 'started' === $row['status'] && $row['lease_expires'] < $this->now;
			if ( ! in_array( $row['status'], array( 'failed', 'reset' ), true ) && ! $expired && ! ( $reclaim_done && 'done' === $row['status'] ) ) {
				return null;
			}
			$this->rows[ $id ] = array(
				'status'        => 'started',
				'lease_token'   => $token,
				'lease_expires' => $this->now + $lease_seconds,
				'attempts'      => $row['attempts'] + 1,
				'last_line'     => $last_line,
				'error'         => null,
			) + $row;
			return $this->rows[ $id ];
		}
		$id                = $this->next_id++;
		$this->rows[ $id ] = array(
			'id'            => $id,
			'stage'         => $stage,
			'capture_id'    => $capture_id,
			'day'           => $day,
			'first_line'    => $first_line,
			'last_line'     => $last_line,
			'status'        => 'started',
			'lease_token'   => $token,
			'lease_expires' => $this->now + $lease_seconds,
			'attempts'      => 1,
			'tokens_in'     => 0,
			'tokens_out'    => 0,
			'error'         => null,
			'started_gmt'   => gmdate( 'Y-m-d H:i:s', $this->now ),
		);
		return $this->rows[ $id ];
	}

	public function update( int $id, string $token, array $fields ): bool {
		if ( ! isset( $this->rows[ $id ] ) || $token !== $this->rows[ $id ]['lease_token'] ) {
			return false;
		}
		$this->rows[ $id ] = $fields + $this->rows[ $id ];
		return true;
	}

	public function finish( int $id, string $token, array $fields ): bool {
		if ( ! isset( $this->rows[ $id ] ) || $token !== $this->rows[ $id ]['lease_token'] ) {
			return false;
		}
		$this->rows[ $id ] = array(
			'lease_token'  => '',
			'finished_gmt' => gmdate( 'Y-m-d H:i:s', $this->now ),
		) + $fields + $this->rows[ $id ];
		return true;
	}

	public function digested_by_capture(): array {
		$digested = array();
		foreach ( $this->rows as $row ) {
			if ( 'extract' === $row['stage'] && in_array( $row['status'], self::DIGESTED, true ) ) {
				$digested[ $row['capture_id'] ] = max( $digested[ $row['capture_id'] ] ?? 0, (int) $row['last_line'] );
			}
		}
		return $digested;
	}

	public function reset_capture( int $capture_id ): array {
		$reset = array();
		foreach ( $this->rows as $id => $row ) {
			if ( 'extract' === $row['stage'] && $capture_id === $row['capture_id'] && in_array( $row['status'], array( 'done', 'skipped', 'failed' ), true ) ) {
				$reset[]           = $row;
				$this->rows[ $id ] = array(
					'status'      => 'reset',
					'attempts'    => 0,
					'changes'     => null,
					'lease_token' => '',
				) + $row;
			}
		}
		return $reset;
	}

	public function tokens_on( string $stage, string $day ): int {
		$sum = 0;
		foreach ( $this->rows as $row ) {
			if ( $stage === $row['stage'] && $day === $row['day'] ) {
				$sum += (int) $row['tokens_in'];
			}
		}
		return $sum;
	}

	public function recent( array $statuses, int $limit = 20 ): array {
		$rows = array_values( array_filter( $this->rows, static fn ( array $row ): bool => in_array( $row['status'], $statuses, true ) ) );
		return array_slice( array_reverse( $rows ), 0, $limit );
	}

	public function spent_since( string $since_gmt ): array {
		$spent = array();
		foreach ( $this->rows as $row ) {
			if ( ( $row['finished_gmt'] ?? '' ) < $since_gmt ) {
				continue;
			}
			$stage           = (string) $row['stage'];
			$spent[ $stage ] ??= array(
				'units'      => 0,
				'tokens_in'  => 0,
				'tokens_out' => 0,
				'cost_usd'   => null,
			);
			++$spent[ $stage ]['units'];
			$spent[ $stage ]['tokens_in']  += (int) $row['tokens_in'];
			$spent[ $stage ]['tokens_out'] += (int) $row['tokens_out'];
			if ( isset( $row['cost_usd'] ) ) {
				$spent[ $stage ]['cost_usd'] = ( $spent[ $stage ]['cost_usd'] ?? 0.0 ) + (float) $row['cost_usd'];
			}
		}
		return $spent;
	}

	public function calibration(): array {
		$sum = array(
			'units'      => 0,
			'est_tokens' => 0,
			'tokens_in'  => 0,
			'tokens_out' => 0,
		);
		foreach ( $this->rows as $row ) {
			if ( 'extract' === $row['stage'] && 'done' === $row['status'] && (int) ( $row['est_tokens'] ?? 0 ) > 0 ) {
				++$sum['units'];
				$sum['est_tokens'] += (int) $row['est_tokens'];
				$sum['tokens_in']  += (int) $row['tokens_in'];
				$sum['tokens_out'] += (int) $row['tokens_out'];
			}
		}
		return $sum;
	}

	public function counts(): array {
		$counts = array();
		foreach ( $this->rows as $row ) {
			$counts[ $row['stage'] ][ $row['status'] ] = ( $counts[ $row['stage'] ][ $row['status'] ] ?? 0 ) + 1;
		}
		return $counts;
	}
}
