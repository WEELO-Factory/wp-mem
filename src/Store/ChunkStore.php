<?php
/**
 * Where capture chunks live. The wpdb implementation is the real one; tests
 * use an in-memory store with the same contract.
 *
 * Row statuses: `stored` (an accepted chunk with its body), `oversize` (an
 * accepted line range the hook could not send, kept as a visible gap),
 * `conflict` (a re-sent range whose bytes differ, kept for the owner, never
 * merged; C4) and `quarantine` (a rejected upload, with its reason and size).
 * Only `stored` and `oversize` rows count towards the lines a capture holds.
 *
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem\Store;

interface ChunkStore {

	public const HELD = array( 'stored', 'oversize' );

	/**
	 * @param array<string, mixed> $row  Columns other than id, body and stored_bytes.
	 * @param string|null          $text The chunk's text; the store compresses it.
	 * @return int The new row id.
	 */
	public function insert( array $row, ?string $text = null ): int;

	/**
	 * @param array<string, mixed> $fields
	 */
	public function update( int $id, array $fields ): void;

	/** The last line of the contiguous run the capture holds, 0 when it holds none. */
	public function held_through( int $capture_id ): int;

	public function next_seq( int $capture_id ): int;

	/**
	 * Rows with exactly this line range, without bodies, in seq order.
	 *
	 * @param list<string> $statuses
	 * @return list<array<string, mixed>>
	 */
	public function find_range( int $capture_id, int $first_line, int $last_line, array $statuses ): array;

	/**
	 * Rows ending at or after $from_line, without bodies, by first line then seq.
	 *
	 * @param list<string> $statuses
	 * @return list<array<string, mixed>>
	 */
	public function rows( int $capture_id, array $statuses, int $from_line = 0, bool $newest_first = false ): array;

	/** The chunk's text, decompressed; null for a row without a body. */
	public function text( int $id ): ?string;

	/**
	 * @return array<int, int> Capture id => last line held, for every capture holding lines.
	 */
	public function held_by_capture(): array;

	/**
	 * @return array<string, array{rows: int, bytes: int, stored_bytes: int, redactions: int}> Per status.
	 */
	public function totals(): array;

	/** Compressed bytes stored since the given UTC time ('Y-m-d H:i:s'). */
	public function stored_bytes_since( string $since_gmt ): int;
}
