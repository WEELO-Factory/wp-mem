<?php
/**
 * Captures: per-turn transcript deltas, stored append-only (R7, D11).
 *
 * One capture post per uploader class, harness and session; its chunks live
 * in the chunk table, never under the document root. The protocol accepts a
 * chunk only when it starts right after the last line the capture holds and
 * answers every other range with that line, so the hook resends from there;
 * nothing is acknowledged past a gap (O2). A re-sent range with other bytes
 * is kept as a conflict for the owner, never merged (C4). A chunk is at most
 * 8 MB of gzip and is inflated as a stream that stops at 64 MB (A7); a
 * rejected upload leaves a quarantine row with its reason and size, so a
 * failed upload is a visible gap, never silence.
 *
 * Before a chunk is stored, every string in every line goes through the
 * secrets deny-list; the stored copy carries `[REDACTED:<pattern>]` and the
 * agent machine keeps the original.
 *
 * The uploader's role decides the capture's `source` (D17): `hook` for a
 * machine's capture_hook user, `agent_supplied` for anyone else. Only hook
 * captures ground `user_said`, and the two never share a capture post.
 *
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem;

use WP_Error;
use WpMem\Store\ChunkStore;
use WpMem\Store\WpdbChunkStore;

final class Capture {

	public const MAX_GZIP_BYTES    = 8 * 1024 * 1024;
	public const MAX_INFLATE_BYTES = 64 * 1024 * 1024;

	/** Gzip bytes the ability accepts as base64, for doors that cannot send a raw body (A6). */
	public const MAX_BASE64_GZIP_BYTES = 2 * 1024 * 1024;

	public const SOURCE_HOOK  = 'hook';
	public const SOURCE_AGENT = 'agent_supplied';

	private const INFLATE_STEP = 4096;

	private static ?self $instance = null;

	public function __construct( private ChunkStore $chunks ) {}

	public static function instance(): self {
		return self::$instance ??= new self( new WpdbChunkStore() );
	}

	/**
	 * Replaces the shared instance; tests pass an in-memory store, null resets.
	 */
	public static function use( ?self $capture ): void {
		self::$instance = $capture;
	}

	public function chunks(): ChunkStore {
		return $this->chunks;
	}

	/**
	 * Receives one chunk or one oversize declaration.
	 *
	 * @param array<string, mixed> $input harness, session_id, first_line, last_line, sha256, and one of
	 *                                    `body` (gzip bytes) or `oversize_bytes`; optionally failed_attempts
	 *                                    and first_failure from the hook's cursor (D12).
	 * @return array<string, mixed>|WP_Error
	 */
	public function receive( array $input, string $source, int $uploader ): array|WP_Error {
		$harness = (string) ( $input['harness'] ?? '' );
		$session = (string) ( $input['session_id'] ?? '' );
		$first   = (int) ( $input['first_line'] ?? 0 );
		$last    = (int) ( $input['last_line'] ?? 0 );
		$sha256  = strtolower( (string) ( $input['sha256'] ?? '' ) );

		if ( ! in_array( $harness, Transcript::HARNESSES, true ) ) {
			return new WP_Error( 'wpmem_capture_harness', 'harness must be one of: ' . implode( ', ', Transcript::HARNESSES ) . '.', array( 'status' => 400 ) );
		}
		if ( 1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/', $session ) ) {
			return new WP_Error( 'wpmem_capture_session', 'session_id must be 1 to 128 letters, digits, dots, dashes, colons or underscores.', array( 'status' => 400 ) );
		}
		if ( $first < 1 || $last < $first ) {
			return new WP_Error( 'wpmem_capture_range', 'first_line must be at least 1 and last_line at least first_line.', array( 'status' => 400 ) );
		}
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $sha256 ) ) {
			return new WP_Error( 'wpmem_capture_sha256', 'sha256 must be the hex sha256 of the uncompressed lines.', array( 'status' => 400 ) );
		}
		$body     = isset( $input['body'] ) ? (string) $input['body'] : null;
		$oversize = isset( $input['oversize_bytes'] ) ? max( 0, (int) $input['oversize_bytes'] ) : null;
		if ( null === $body && null === $oversize ) {
			return new WP_Error( 'wpmem_capture_body', 'Send the lines as a gzip body, or declare them with oversize_bytes.', array( 'status' => 400 ) );
		}

		$capture_id = $this->capture_post( $source, $harness, $session, $uploader );
		if ( $capture_id instanceof WP_Error ) {
			return $capture_id;
		}
		$this->record_gap_report( $capture_id, $input );

		$held = $this->chunks->held_through( $capture_id );
		if ( $first > $held + 1 ) {
			return self::result( 'gap', $capture_id, $held );
		}
		if ( $last <= $held ) {
			return $this->resent( $capture_id, $held, $first, $last, $sha256, $body, $source, $uploader );
		}
		if ( $first <= $held ) {
			return self::result( 'overlap', $capture_id, $held );
		}

		$row = array(
			'capture_id'  => $capture_id,
			'first_line'  => $first,
			'last_line'   => $last,
			'source'      => $source,
			'sha256'      => $sha256,
			'uploader'    => $uploader,
			'created_gmt' => gmdate( 'Y-m-d H:i:s' ),
		);

		if ( null !== $oversize ) {
			$row += array(
				'seq'    => $this->chunks->next_seq( $capture_id ),
				'status' => 'oversize',
				'bytes'  => $oversize,
				'reason' => 'line_too_large',
			);
			$chunk_id = $this->chunks->insert( $row );
			$this->after_store( $capture_id, $last, $row['seq'], 0, null );
			return self::result( 'oversize', $capture_id, $last, array( 'chunk_id' => $chunk_id ) );
		}

		if ( strlen( (string) $body ) > self::MAX_GZIP_BYTES ) {
			return $this->reject( $row, 'chunk_too_large', strlen( (string) $body ), $held );
		}
		$text = self::inflate( (string) $body );
		if ( $text instanceof WP_Error ) {
			return $this->reject( $row, $text->get_error_code(), strlen( (string) $body ), $held );
		}
		if ( ! hash_equals( $sha256, hash( 'sha256', $text ) ) ) {
			return $this->reject( $row, 'sha256_mismatch', strlen( $text ), $held );
		}
		if ( ! str_ends_with( $text, "\n" ) || substr_count( $text, "\n" ) !== $last - $first + 1 ) {
			return $this->reject( $row, 'line_count_mismatch', strlen( $text ), $held );
		}

		$prepared = self::prepare( $text );
		$row     += array(
			'seq'        => $this->chunks->next_seq( $capture_id ),
			'status'     => 'stored',
			'bytes'      => strlen( $text ),
			'redactions' => $prepared['redactions'],
			'first_gmt'  => null === $prepared['first_time'] ? null : gmdate( 'Y-m-d H:i:s', $prepared['first_time'] ),
			'last_gmt'   => null === $prepared['last_time'] ? null : gmdate( 'Y-m-d H:i:s', $prepared['last_time'] ),
		);
		$chunk_id = $this->chunks->insert( $row, $prepared['text'] );
		$this->after_store( $capture_id, $last, $row['seq'], $prepared['redactions'], 1 === $first ? $prepared['first_time'] : null );

		return self::result(
			'stored',
			$capture_id,
			$last,
			array(
				'chunk_id'   => $chunk_id,
				'redactions' => $prepared['redactions'],
			)
		);
	}

	/**
	 * Inflates a gzip stream in small steps and stops once the output passes
	 * the limit, so a small bomb never allocates its full size (A7).
	 */
	public static function inflate( string $gzip, int $limit = self::MAX_INFLATE_BYTES ): string|WP_Error {
		if ( strlen( $gzip ) < 18 || "\x1f\x8b" !== substr( $gzip, 0, 2 ) ) {
			return new WP_Error( 'not_gzip', 'The body is not a gzip stream.' );
		}
		$context = inflate_init( ZLIB_ENCODING_GZIP );
		if ( false === $context ) {
			return new WP_Error( 'not_gzip', 'zlib could not start inflating.' );
		}
		$out    = '';
		$length = strlen( $gzip );
		for ( $offset = 0; $offset < $length; $offset += self::INFLATE_STEP ) {
			$piece = @inflate_add( $context, substr( $gzip, $offset, self::INFLATE_STEP ), ZLIB_SYNC_FLUSH ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $piece ) {
				return new WP_Error( 'not_gzip', 'The gzip stream is corrupt.' );
			}
			$out .= $piece;
			if ( strlen( $out ) > $limit ) {
				return new WP_Error( 'inflate_limit', sprintf( 'The chunk inflates past %d bytes.', $limit ) );
			}
		}
		if ( ZLIB_STREAM_END !== inflate_get_status( $context ) ) {
			return new WP_Error( 'not_gzip', 'The gzip stream is truncated.' );
		}
		return $out;
	}

	/**
	 * Redacts secrets in every string of every line and finds the first and
	 * last timestamps. A line without secrets keeps its exact bytes; a line
	 * with one is re-encoded, so the stored JSON stays valid.
	 *
	 * @return array{text: string, redactions: int, first_time: ?int, last_time: ?int}
	 */
	public static function prepare( string $text ): array {
		$out   = array();
		$total = 0;
		$first = null;
		$last  = null;
		foreach ( explode( "\n", substr( $text, 0, -1 ) ) as $line ) {
			$entry = json_decode( $line );
			if ( ! is_object( $entry ) && ! is_array( $entry ) ) {
				$redacted = Secrets::redact( $line );
				$out[]    = $redacted['text'];
				$total   += $redacted['total'];
				continue;
			}
			$time = Transcript::time_of( $entry );
			if ( null !== $time ) {
				$first ??= $time;
				$last    = $time;
			}
			$strings = array();
			self::collect_strings( $entry, $strings );
			if ( array() === Secrets::find( implode( "\n", $strings ) ) ) {
				$out[] = $line;
				continue;
			}
			$count = 0;
			$entry = self::redact_strings( $entry, $count );
			if ( 0 === $count ) {
				$out[] = $line;
				continue;
			}
			$total += $count;
			$out[]  = (string) json_encode( $entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		}
		return array(
			'text'       => implode( "\n", $out ) . "\n",
			'redactions' => $total,
			'first_time' => $first,
			'last_time'  => $last,
		);
	}

	/**
	 * Splits a chunk's text into its lines, without the newlines.
	 *
	 * @return list<string>
	 */
	public static function lines( string $text ): array {
		return '' === $text ? array() : explode( "\n", rtrim( $text, "\n" ) );
	}

	/**
	 * Finds the capture post for this uploader class, harness and session, or creates it.
	 */
	private function capture_post( string $source, string $harness, string $session, int $uploader ): int|WP_Error {
		$key = $source . ':' . $harness . ':' . $session;
		$ids = get_posts(
			array(
				'post_type'              => Model::POST_TYPE,
				'post_status'            => 'any',
				'meta_key'               => Model::meta_key( 'capture_key' ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'             => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'fields'                 => 'ids',
				'numberposts'            => 1,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
			)
		);
		if ( isset( $ids[0] ) ) {
			return (int) $ids[0];
		}

		$meta = array(
			'kind'              => 'capture',
			'content_origin'    => 'tool_output',
			'use_class'         => 'observation',
			'session_id'        => $session,
			'harness'           => $harness,
			'source'            => $source,
			'capture_key'       => $key,
			'held_through'      => 0,
			'last_seq'          => 0,
			'redactions'        => 0,
			'failed_attempts'   => 0,
			'client_request_id' => 'capture:' . $key,
		);
		$prefixed = array();
		foreach ( $meta as $name => $value ) {
			$prefixed[ Model::meta_key( $name ) ] = $value;
		}
		$id = wp_insert_post(
			wp_slash(
				array(
					'post_type'      => Model::POST_TYPE,
					'post_status'    => 'publish',
					'post_title'     => sprintf( 'Capture: %s session %s', $harness, substr( $session, 0, 8 ) ),
					'post_content'   => 'Digest pending: stage 1 has not read this session yet.',
					'post_author'    => $uploader,
					'comment_status' => 'closed',
					'ping_status'    => 'closed',
					'meta_input'     => $prefixed,
				)
			),
			true
		);
		if ( $id instanceof WP_Error ) {
			return $id;
		}
		wp_set_object_terms( (int) $id, Model::DEFAULT_SPACE, Model::SPACE_TAXONOMY );
		return (int) $id;
	}

	/**
	 * A range the capture already holds: the same bytes are a no-op, other
	 * bytes for the same range become a conflict row (C4).
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private function resent( int $capture_id, int $held, int $first, int $last, string $sha256, ?string $body, string $source, int $uploader ): array|WP_Error {
		$same = $this->chunks->find_range( $capture_id, $first, $last, ChunkStore::HELD );
		if ( array() === $same || null === $body || hash_equals( (string) $same[0]['sha256'], $sha256 ) ) {
			return self::result( 'duplicate', $capture_id, $held );
		}
		foreach ( $this->chunks->find_range( $capture_id, $first, $last, array( 'conflict' ) ) as $conflict ) {
			if ( hash_equals( (string) $conflict['sha256'], $sha256 ) ) {
				return self::result( 'conflict', $capture_id, $held, array( 'chunk_id' => (int) $conflict['id'] ) );
			}
		}
		$text = strlen( $body ) > self::MAX_GZIP_BYTES ? new WP_Error( 'chunk_too_large', '' ) : self::inflate( $body );
		$row  = array(
			'capture_id'  => $capture_id,
			'seq'         => $this->chunks->next_seq( $capture_id ),
			'first_line'  => $first,
			'last_line'   => $last,
			'status'      => 'conflict',
			'source'      => $source,
			'sha256'      => $sha256,
			'bytes'       => is_string( $text ) ? strlen( $text ) : strlen( $body ),
			'reason'      => is_string( $text ) ? 'range_resent_with_other_bytes' : $text->get_error_code(),
			'uploader'    => $uploader,
			'created_gmt' => gmdate( 'Y-m-d H:i:s' ),
		);
		$chunk_id = $this->chunks->insert( $row, is_string( $text ) ? self::prepare( $text )['text'] : null );
		return self::result( 'conflict', $capture_id, $held, array( 'chunk_id' => $chunk_id ) );
	}

	/**
	 * Leaves a quarantine row for a rejected upload, one per range and reason.
	 *
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private function reject( array $row, string $reason, int $bytes, int $held ): array {
		$capture_id = (int) $row['capture_id'];
		foreach ( $this->chunks->find_range( $capture_id, (int) $row['first_line'], (int) $row['last_line'], array( 'quarantine' ) ) as $existing ) {
			if ( $reason === $existing['reason'] ) {
				$this->chunks->update(
					(int) $existing['id'],
					array(
						'attempts'    => (int) $existing['attempts'] + 1,
						'bytes'       => $bytes,
						'created_gmt' => gmdate( 'Y-m-d H:i:s' ),
					)
				);
				return self::result( 'rejected', $capture_id, $held, array( 'reason' => $reason ) );
			}
		}
		$this->chunks->insert(
			$row + array(
				'seq'    => $this->chunks->next_seq( $capture_id ),
				'status' => 'quarantine',
				'bytes'  => $bytes,
				'reason' => $reason,
			)
		);
		return self::result( 'rejected', $capture_id, $held, array( 'reason' => $reason ) );
	}

	private function after_store( int $capture_id, int $held, int $seq, int $redactions, ?int $session_start ): void {
		update_post_meta( $capture_id, Model::meta_key( 'held_through' ), $held );
		update_post_meta( $capture_id, Model::meta_key( 'last_seq' ), $seq );
		if ( $redactions > 0 ) {
			$total = (int) get_post_meta( $capture_id, Model::meta_key( 'redactions' ), true );
			update_post_meta( $capture_id, Model::meta_key( 'redactions' ), $total + $redactions );
		}
		if ( null !== $session_start ) {
			// The capture's post_date is the session start (plan 4.1), so captures sort by when they happened.
			$gmt = gmdate( 'Y-m-d H:i:s', $session_start );
			wp_update_post(
				array(
					'ID'            => $capture_id,
					'post_date_gmt' => $gmt,
					'post_date'     => get_date_from_gmt( $gmt ),
				)
			);
		}
	}

	/**
	 * Stores the hook's failure report on the capture post (D12).
	 *
	 * @param array<string, mixed> $input
	 */
	private function record_gap_report( int $capture_id, array $input ): void {
		$attempts = (int) ( $input['failed_attempts'] ?? 0 );
		if ( $attempts < 1 ) {
			return;
		}
		$total = (int) get_post_meta( $capture_id, Model::meta_key( 'failed_attempts' ), true );
		update_post_meta( $capture_id, Model::meta_key( 'failed_attempts' ), $total + $attempts );
		update_post_meta(
			$capture_id,
			Model::meta_key( 'last_gap' ),
			(string) wp_json_encode(
				array(
					'attempts'      => $attempts,
					'first_failure' => (string) ( $input['first_failure'] ?? '' ),
					'reported_gmt'  => gmdate( 'Y-m-d\TH:i:s\Z' ),
				)
			)
		);
	}

	/**
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	private static function result( string $status, int $capture_id, int $held, array $extra = array() ): array {
		return array(
			'status'       => $status,
			'capture_id'   => $capture_id,
			'held_through' => $held,
		) + $extra;
	}

	/**
	 * @param list<string> $strings
	 */
	private static function collect_strings( mixed $value, array &$strings ): void {
		if ( is_string( $value ) ) {
			$strings[] = $value;
		} elseif ( is_array( $value ) || is_object( $value ) ) {
			foreach ( (array) $value as $item ) {
				self::collect_strings( $item, $strings );
			}
		}
	}

	private static function redact_strings( mixed $value, int &$count ): mixed {
		if ( is_string( $value ) ) {
			$redacted = Secrets::redact( $value );
			$count   += $redacted['total'];
			return $redacted['text'];
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $index => $item ) {
				$value[ $index ] = self::redact_strings( $item, $count );
			}
			return $value;
		}
		if ( is_object( $value ) ) {
			foreach ( get_object_vars( $value ) as $key => $item ) {
				if ( '' !== $key ) {
					$value->$key = self::redact_strings( $item, $count );
				}
			}
		}
		return $value;
	}
}
