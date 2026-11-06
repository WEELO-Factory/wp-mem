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
 * An uploader may declare lines of a chunk agent-written, for a prompt an
 * agent wrote without the agent marker: the capture keeps the declaration
 * and those lines' typed text never grounds anything. A declaration can only
 * lower authority, so any uploader may make one. A Codex session that
 * `codex exec` started is a program's run, read from its first line.
 *
 * A backfill upload that creates a capture leaves it held: stage 1 reads
 * none of it until the owner, having seen what it would cost, releases it
 * (`wp memory backfill --release`). With the backfill's first day, no day
 * of the capture before it is ever dreamed.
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

	/** HTTP status per protocol outcome on the raw route; the rest are 200. */
	private const HTTP_STATUS = array(
		'gap'      => 409,
		'overlap'  => 409,
		'rejected' => 422,
	);

	private static ?self $instance = null;

	/**
	 * Raw bodies received by the upload route, by one-time token, for this request only.
	 *
	 * @var array<string, string>
	 */
	private static array $uploads = array();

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

	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'register_route' ) );
	}

	/**
	 * `POST /wp-json/memory/v1/capture`: a gzip body with the range in headers.
	 */
	public static function register_route(): void {
		register_rest_route(
			'memory/v1',
			'/capture',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'handle_upload' ),
				'permission_callback' => static fn (): bool => current_user_can( 'capture_memories' ),
			)
		);
	}

	/**
	 * Hands the raw body to the `memory/capture` ability through a one-time
	 * token, so every door runs the same ability and one code path (A6).
	 */
	public static function handle_upload( \WP_REST_Request $request ): \WP_REST_Response|WP_Error {
		$ability = wp_get_ability( 'memory/capture' );
		if ( null === $ability ) {
			return new WP_Error( 'wpmem_no_abilities', 'The Abilities API is not available on this site.', array( 'status' => 500 ) );
		}
		$input = array(
			'harness'    => (string) $request->get_header( 'x_wpmem_harness' ),
			'session_id' => (string) $request->get_header( 'x_wpmem_session' ),
			'first_line' => (int) $request->get_header( 'x_wpmem_first_line' ),
			'last_line'  => (int) $request->get_header( 'x_wpmem_last_line' ),
			'sha256'     => strtolower( (string) $request->get_header( 'x_wpmem_sha256' ) ),
		);
		foreach ( array(
			'failed_attempts' => 'x_wpmem_failed_attempts',
			'oversize_bytes'  => 'x_wpmem_oversize',
		) as $field => $header ) {
			$value = (string) $request->get_header( $header );
			if ( '' !== $value ) {
				$input[ $field ] = (int) $value;
			}
		}
		$first_failure = (string) $request->get_header( 'x_wpmem_first_failure' );
		if ( '' !== $first_failure ) {
			$input['first_failure'] = $first_failure;
		}
		$backfill = (string) $request->get_header( 'x_wpmem_backfill' );
		if ( '' !== $backfill ) {
			$input['backfill'] = $backfill;
		}
		$agent_lines = (string) $request->get_header( 'x_wpmem_agent_lines' );
		if ( '' !== $agent_lines ) {
			$input['agent_lines'] = array_values( array_filter( array_map( 'intval', explode( ',', $agent_lines ) ), static fn ( int $line ): bool => $line > 0 ) );
		}

		$token = null;
		if ( ! isset( $input['oversize_bytes'] ) ) {
			$token                   = wp_generate_password( 32, false, false );
			self::$uploads[ $token ] = (string) $request->get_body();
			$input['upload_token']   = $token;
		}
		try {
			$result = $ability->execute( $input );
		} finally {
			if ( null !== $token ) {
				unset( self::$uploads[ $token ] );
			}
		}
		if ( $result instanceof WP_Error ) {
			return $result;
		}
		$response = new \WP_REST_Response( $result, self::HTTP_STATUS[ $result['status'] ] ?? 200 );
		$response->header( 'X-WpMem-Held-Through', (string) $result['held_through'] );
		return $response;
	}

	/**
	 * The `memory/capture` ability: the body arrives through the raw route's
	 * token or as base64, then one path stores it.
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|WP_Error
	 */
	public static function execute( array $input ): array|WP_Error {
		$token = (string) ( $input['upload_token'] ?? '' );
		$data  = $input['body_base64'] ?? null;
		unset( $input['upload_token'], $input['body_base64'] );

		if ( '' !== $token ) {
			if ( ! isset( self::$uploads[ $token ] ) ) {
				return new WP_Error( 'wpmem_capture_token', 'upload_token is only valid inside the upload route\'s own request.', array( 'status' => 400 ) );
			}
			$input['body'] = self::$uploads[ $token ];
		} elseif ( null !== $data ) {
			$body = base64_decode( (string) $data, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false === $body ) {
				return new WP_Error( 'wpmem_capture_base64', 'body_base64 is not valid base64.', array( 'status' => 400 ) );
			}
			if ( strlen( $body ) > self::MAX_BASE64_GZIP_BYTES ) {
				return new WP_Error( 'wpmem_capture_base64_size', 'body_base64 carries at most 2 MB of gzip; split the lines or use the upload route.', array( 'status' => 413 ) );
			}
			$input['body'] = $body;
		}

		$source = self::current_source();
		$result = self::instance()->receive( $input, $source, get_current_user_id() );
		if ( is_array( $result ) && self::SOURCE_AGENT === $source ) {
			$result = Abilities::with_offer( $result );
		}
		return $result;
	}

	/**
	 * `hook` for a machine's capture_hook user, `agent_supplied` for anyone else (D17).
	 */
	public static function current_source(): string {
		$user = wp_get_current_user();
		return in_array( Model::ROLE_HOOK, (array) ( $user->roles ?? array() ), true ) ? self::SOURCE_HOOK : self::SOURCE_AGENT;
	}

	/**
	 * Whether a person typed this quote in a hook capture of the session (D17).
	 * Newest chunks first: the quote is usually in the turn that just ended.
	 */
	public function quote_confirmed( string $session_id, string $quote ): bool {
		if ( '' === $session_id || '' === trim( $quote ) ) {
			return false;
		}
		foreach ( $this->hook_captures( $session_id ) as $capture_id ) {
			$harness     = (string) get_post_meta( $capture_id, Model::meta_key( 'harness' ), true );
			$agent_lines = self::agent_lines( $capture_id );
			$program     = self::program_run( $capture_id );
			foreach ( $this->chunks->rows( $capture_id, array( 'stored' ), 0, true ) as $row ) {
				$text = $this->chunks->text( (int) $row['id'] );
				if ( null !== $text && Transcript::contains_quote( Transcript::parts( $harness, self::lines( $text ), (int) $row['first_line'], $agent_lines, $program ), $quote ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether the capture is a program's run, so a person typed none of it.
	 */
	public static function program_run( int $capture_id ): bool {
		return '' !== (string) get_post_meta( $capture_id, Model::meta_key( 'program_run' ), true );
	}

	/**
	 * Whether a backfill created the capture and the owner has not released it yet.
	 */
	public static function on_hold( int $capture_id ): bool {
		return '' !== (string) get_post_meta( $capture_id, Model::meta_key( 'hold' ), true );
	}

	/**
	 * Lines of the capture its uploader declared agent-written.
	 *
	 * @return list<int>
	 */
	public static function agent_lines( int $capture_id ): array {
		$stored = json_decode( (string) get_post_meta( $capture_id, Model::meta_key( 'agent_lines' ), true ), true );
		return is_array( $stored ) ? array_values( array_map( 'intval', $stored ) ) : array();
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

		$capture_id = $this->capture_post( $source, $harness, $session, $uploader, (string) ( $input['backfill'] ?? '' ) );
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
		// The declarations land with the lines they cover, so stage 1 never reads them without.
		$agent_lines = $this->declare_agent_lines( $capture_id, (array) ( $input['agent_lines'] ?? array() ), $first, $last );
		if ( 1 === $first ) {
			$program = Transcript::program_run( $harness, (string) ( self::lines( $prepared['text'] )[0] ?? '' ) );
			if ( '' !== $program ) {
				update_post_meta( $capture_id, Model::meta_key( 'program_run' ), $program );
			}
		}
		$chunk_id = $this->chunks->insert( $row, $prepared['text'] );
		$this->after_store( $capture_id, $last, $row['seq'], $prepared['redactions'], 1 === $first ? $prepared['first_time'] : null );
		if ( self::SOURCE_HOOK === $source ) {
			$this->ground_pending( $session, Transcript::parts( $harness, self::lines( $prepared['text'] ), $first, $agent_lines, self::program_run( $capture_id ) ) );
		}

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
	 * A backfill upload creates it held for the owner, and its date, when given, is the first day dreamed.
	 */
	private function capture_post( string $source, string $harness, string $session, int $uploader, string $backfill = '' ): int|WP_Error {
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
		if ( '' !== $backfill ) {
			$meta['hold'] = 'backfill';
			if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $backfill ) ) {
				$meta['dream_from'] = $backfill;
			}
		}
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

	/**
	 * Adds the chunk's declared agent lines to the capture's; lines outside the chunk are ignored.
	 *
	 * @param array<int, mixed> $declared
	 * @return list<int> Every line of the capture declared so far.
	 */
	private function declare_agent_lines( int $capture_id, array $declared, int $first, int $last ): array {
		$known = self::agent_lines( $capture_id );
		$new   = array_filter( array_map( 'intval', $declared ), static fn ( int $line ): bool => $line >= $first && $line <= $last );
		if ( array() === array_diff( $new, $known ) ) {
			return $known;
		}
		$all = array_values( array_unique( array_merge( $known, $new ) ) );
		sort( $all );
		update_post_meta( $capture_id, Model::meta_key( 'agent_lines' ), (string) wp_json_encode( $all ) );
		return $all;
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
			$gmt = gmdate( 'Y-m-d H:i:s', min( $session_start, time() ) );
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
	 * @return list<int>
	 */
	private function hook_captures( string $session_id ): array {
		$ids = get_posts(
			array(
				'post_type'              => Model::POST_TYPE,
				'post_status'            => 'publish',
				'fields'                 => 'ids',
				'numberposts'            => 10,
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'   => Model::meta_key( 'session_id' ),
						'value' => $session_id,
					),
					array(
						'key'   => Model::meta_key( 'source' ),
						'value' => self::SOURCE_HOOK,
					),
					array(
						'key'   => Model::meta_key( 'kind' ),
						'value' => 'capture',
					),
				),
			)
		);
		return array_map( 'intval', $ids );
	}

	/**
	 * Memories of this session whose quote was not yet confirmed are checked
	 * against the human turns that just arrived; a match restores the claim.
	 *
	 * @param list<array{line: int, time: ?int, kind: string, text: string}> $parts
	 */
	private function ground_pending( string $session_id, array $parts ): void {
		if ( ! in_array( 'human', array_column( $parts, 'kind' ), true ) ) {
			return;
		}
		$ids = get_posts(
			array(
				'post_type'              => Model::POST_TYPE,
				'post_status'            => array( 'publish', 'quarantine' ),
				'fields'                 => 'ids',
				'numberposts'            => 50,
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'   => Model::meta_key( 'session_id' ),
						'value' => $session_id,
					),
					array(
						'key'   => Model::meta_key( 'unverified_origin' ),
						'value' => '1',
					),
				),
			)
		);
		foreach ( array_map( 'intval', $ids ) as $id ) {
			if ( ! Transcript::contains_quote( $parts, (string) get_post_meta( $id, Model::meta_key( 'quote' ), true ) ) ) {
				continue;
			}
			$grounded = Abilities::ground(
				(string) get_post_meta( $id, Model::meta_key( 'asserted_origin' ), true ),
				(string) get_post_meta( $id, Model::meta_key( 'asserted_use_class' ), true ),
				true
			);
			update_post_meta( $id, Model::meta_key( 'content_origin' ), $grounded['content_origin'] );
			update_post_meta( $id, Model::meta_key( 'use_class' ), $grounded['use_class'] );
			update_post_meta( $id, Model::meta_key( 'unverified_origin' ), false );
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
