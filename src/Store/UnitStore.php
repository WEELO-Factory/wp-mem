<?php
/**
 * Where dream units live. A unit is (stage, space, capture, day, first line);
 * its row is also its lease, so two runners never do the same work and the
 * plugin needs no GET_LOCK, which SQLite lacks.
 *
 * Statuses: `started` (leased until lease_expires_gmt), `done`, `failed`
 * (retried by the next run), `skipped` (given up after repeated failures,
 * or before a backfill's window, listed in status for the owner) and
 * `reset` (the owner asked for its capture to be dreamed again). `done` and
 * `skipped` units count as digested, so one bad unit never blocks the rest
 * of a capture; a failed or reset unit can be claimed again.
 *
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem\Store;

interface UnitStore {

	public const DIGESTED = array( 'done', 'skipped' );

	/**
	 * Claims a unit: inserts it as started, or takes over a failed one, an
	 * expired lease, or with $reclaim_done a done one (a daily re-dream).
	 *
	 * @return array<string, mixed>|null The row with its lease token; null when another runner holds it or it is finished.
	 */
	public function claim( string $stage, int $capture_id, string $day, int $first_line, int $last_line, int $lease_seconds, bool $reclaim_done = false ): ?array;

	/**
	 * Updates a unit the caller still holds, keeping its lease: the record of the status
	 * changes it is about to make, for instance.
	 *
	 * @param array<string, mixed> $fields
	 */
	public function update( int $id, string $token, array $fields ): bool;

	/**
	 * Finishes a unit the caller still holds.
	 *
	 * @param array<string, mixed> $fields status (done, failed or skipped) and metrics.
	 */
	public function finish( int $id, string $token, array $fields ): bool;

	/**
	 * @return array<int, int> Capture id => last line digested.
	 */
	public function digested_by_capture(): array;

	/**
	 * Marks every finished extract unit of a capture reset, with no attempts, so stage 1
	 * reads the capture again. A unit that is running is left alone.
	 *
	 * @return list<array<string, mixed>> The rows as they were before the reset.
	 */
	public function reset_capture( int $capture_id ): array;

	/** Provider-reported input tokens of a stage on a day. */
	public function tokens_on( string $stage, string $day ): int;

	/**
	 * @param list<string> $statuses
	 * @return list<array<string, mixed>> Newest first.
	 */
	public function recent( array $statuses, int $limit = 20 ): array;

	/**
	 * @return array<string, array<string, int>> Stage => status => count.
	 */
	public function counts(): array;

	/**
	 * What units finished since a UTC time ('Y-m-d H:i:s') cost, per stage.
	 *
	 * @return array<string, array{units: int, tokens_in: int, tokens_out: int, cost_usd: ?float}>
	 */
	public function spent_since( string $since_gmt ): array;

	/**
	 * Done stage-1 units that carry the plugin's estimate: their count, estimates,
	 * and the provider's input and output tokens.
	 *
	 * @return array{units: int, est_tokens: int, tokens_in: int, tokens_out: int}
	 */
	public function calibration(): array;
}
