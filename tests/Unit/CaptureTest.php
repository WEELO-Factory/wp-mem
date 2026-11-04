<?php
/**
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem\Tests\Unit;

use Brain\Monkey\Functions;
use WP_Error;
use WpMem\Capture;
use WpMem\Model;
use WpMem\Tests\Support\InMemoryChunkStore;
use WpMem\Tests\TestCase;

final class CaptureTest extends TestCase {

	private const SESSION = '0f5c2a9e-7b1d-4c3e-9a8f-1d2e3f4a5b6c';

	private InMemoryChunkStore $store;

	private Capture $capture;

	/** @var array<int, array<string, mixed>> post id => meta key => value */
	private array $meta = array();

	/** @var array<int, array<string, mixed>> */
	private array $posts = array();

	/** @var list<array<string, mixed>> */
	private array $updates = array();

	protected function setUp(): void {
		parent::setUp();
		$this->store   = new InMemoryChunkStore();
		$this->capture = new Capture( $this->store );
		$this->meta    = array();
		$this->posts   = array();
		$this->updates = array();

		Functions\stubs(
			array(
				'wp_slash'            => static fn ( $value ) => $value,
				'wp_set_object_terms' => true,
				'get_date_from_gmt'   => static fn ( string $gmt ): string => $gmt,
				'wp_json_encode'      => static fn ( $value ) => json_encode( $value ),
			)
		);
		Functions\when( 'get_posts' )->alias(
			function ( array $args ): array {
				foreach ( $this->meta as $id => $meta ) {
					if ( isset( $args['meta_key'] ) && ( $meta[ $args['meta_key'] ] ?? null ) === $args['meta_value'] ) {
						return array( $id );
					}
				}
				return array();
			}
		);
		Functions\when( 'wp_insert_post' )->alias(
			function ( array $postarr ): int {
				$id                 = 100 + count( $this->posts );
				$this->posts[ $id ] = $postarr;
				$this->meta[ $id ]  = $postarr['meta_input'];
				return $id;
			}
		);
		Functions\when( 'update_post_meta' )->alias(
			function ( int $id, string $key, $value ): bool {
				$this->meta[ $id ][ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'get_post_meta' )->alias( fn ( int $id, string $key ) => $this->meta[ $id ][ $key ] ?? '' );
		Functions\when( 'wp_update_post' )->alias(
			function ( array $postarr ): int {
				$this->updates[] = $postarr;
				return (int) $postarr['ID'];
			}
		);
	}

	/**
	 * @param list<array<string, mixed>> $entries
	 */
	private static function jsonl( array $entries ): string {
		return implode( "\n", array_map( static fn ( array $entry ): string => (string) json_encode( $entry, JSON_UNESCAPED_SLASHES ), $entries ) ) . "\n";
	}

	private static function turn( string $text, string $time = '2026-11-04T09:00:00Z' ): array {
		return array(
			'type'        => 'user',
			'promptSource' => 'typed',
			'timestamp'   => $time,
			'message'     => array(
				'role'    => 'user',
				'content' => $text,
			),
		);
	}

	/**
	 * A gzip stream of zeros, built without holding the inflated bytes.
	 */
	private static function bomb( int $bytes ): string {
		$context = deflate_init( ZLIB_ENCODING_GZIP, array( 'level' => 9 ) );
		$piece   = str_repeat( "\0", 1024 * 1024 );
		$out     = '';
		for ( $i = 0; $i < intdiv( $bytes, 1024 * 1024 ); $i++ ) {
			$out .= deflate_add( $context, $piece, ZLIB_NO_FLUSH );
		}
		return $out . deflate_add( $context, '', ZLIB_FINISH );
	}

	/**
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>|WP_Error
	 */
	private function send( string $text, int $first, array $extra = array(), string $source = Capture::SOURCE_HOOK ): array|WP_Error {
		$input = $extra + array(
			'harness'    => 'claude-code',
			'session_id' => self::SESSION,
			'first_line' => $first,
			'last_line'  => $first + substr_count( $text, "\n" ) - 1,
			'sha256'     => hash( 'sha256', $text ),
			'body'       => gzencode( $text ),
		);
		return $this->capture->receive( $input, $source, 7 );
	}

	/**
	 * @return list<string>
	 */
	private function statuses(): array {
		return array_values( array_map( static fn ( array $row ): string => $row['first_line'] . '-' . $row['last_line'] . ' ' . $row['status'], $this->store->rows ) );
	}

	public function test_the_first_chunk_creates_the_capture_and_dates_it_at_the_session_start(): void {
		$text   = self::jsonl( array( self::turn( 'Keep the branch named main.', '2026-11-04T08:00:00Z' ), self::turn( 'Thanks.' ) ) );
		$result = $this->send( $text, 1 );

		$this->assertSame( 'stored', $result['status'] );
		$this->assertSame( 2, $result['held_through'] );
		$capture = $result['capture_id'];
		$this->assertSame( 'capture', $this->meta[ $capture ][ Model::meta_key( 'kind' ) ] );
		$this->assertSame( 'hook', $this->meta[ $capture ][ Model::meta_key( 'source' ) ] );
		$this->assertSame( 'hook:claude-code:' . self::SESSION, $this->meta[ $capture ][ Model::meta_key( 'capture_key' ) ] );
		$this->assertSame( 2, $this->meta[ $capture ][ Model::meta_key( 'held_through' ) ] );
		$this->assertSame( '2026-11-04 08:00:00', $this->updates[0]['post_date_gmt'] );
		$this->assertSame( $text, $this->store->text( $result['chunk_id'] ), 'a clean chunk is stored byte for byte' );
		$this->assertSame( '2026-11-04 08:00:00', $this->store->rows[1]['first_gmt'] );
		$this->assertSame( '2026-11-04 09:00:00', $this->store->rows[1]['last_gmt'] );
	}

	public function test_only_a_chunk_that_starts_after_the_held_lines_is_accepted(): void {
		$this->send( self::jsonl( array( self::turn( 'one' ), self::turn( 'two' ) ) ), 1 );

		$gap = $this->send( self::jsonl( array( self::turn( 'five' ) ) ), 5 );
		$this->assertSame( 'gap', $gap['status'] );
		$this->assertSame( 2, $gap['held_through'], 'the reply names the last line held, so the hook resends from there' );

		$overlap = $this->send( self::jsonl( array( self::turn( 'two' ), self::turn( 'three' ) ) ), 2 );
		$this->assertSame( 'overlap', $overlap['status'] );
		$this->assertSame( 2, $overlap['held_through'] );

		$next = $this->send( self::jsonl( array( self::turn( 'three' ) ) ), 3 );
		$this->assertSame( 'stored', $next['status'] );
		$this->assertSame( 3, $next['held_through'] );
		$this->assertSame( array( '1-2 stored', '3-3 stored' ), $this->statuses(), 'nothing is acknowledged past a gap (O2)' );
	}

	public function test_a_resent_range_is_a_no_op_with_the_same_bytes_and_a_conflict_with_others(): void {
		$text = self::jsonl( array( self::turn( 'one' ), self::turn( 'two' ) ) );
		$this->send( $text, 1 );

		$this->assertSame( 'duplicate', $this->send( $text, 1 )['status'] );
		$other    = self::jsonl( array( self::turn( 'one' ), self::turn( 'rewritten' ) ) );
		$conflict = $this->send( $other, 1 );
		$again    = $this->send( $other, 1 );

		$this->assertSame( 'conflict', $conflict['status'] );
		$this->assertSame( 2, $conflict['held_through'], 'a conflict never moves the held line' );
		$this->assertSame( $conflict['chunk_id'], $again['chunk_id'], 'the same conflicting bytes are kept once' );
		$this->assertSame( array( '1-2 stored', '1-2 conflict' ), $this->statuses(), 'kept for the owner, never merged (C4)' );
		$this->assertSame( $other, $this->store->text( $conflict['chunk_id'] ) );
	}

	public function test_hook_and_agent_uploads_of_one_session_never_share_a_capture(): void {
		$hook  = $this->send( self::jsonl( array( self::turn( 'one' ) ) ), 1 );
		$agent = $this->send( self::jsonl( array( self::turn( 'one' ) ) ), 1, array(), Capture::SOURCE_AGENT );

		$this->assertNotSame( $hook['capture_id'], $agent['capture_id'] );
		$this->assertSame( 'stored', $agent['status'] );
		$this->assertSame( 'agent_supplied', $this->meta[ $agent['capture_id'] ][ Model::meta_key( 'source' ) ] );
	}

	public function test_a_gzip_bomb_stops_at_the_inflate_limit_and_leaves_one_quarantine_row(): void {
		$bomb  = self::bomb( Capture::MAX_INFLATE_BYTES + 1024 * 1024 );
		$input = array(
			'body'      => $bomb,
			'sha256'    => str_repeat( 'a', 64 ),
			'last_line' => 1,
		);
		$this->assertLessThan( 200 * 1024, strlen( $bomb ), 'a bomb is small on the wire' );

		$first  = $this->send( '', 1, $input );
		$second = $this->send( '', 1, $input );

		$this->assertSame( 'rejected', $first['status'] );
		$this->assertSame( 'inflate_limit', $first['reason'] );
		$this->assertSame( 0, $first['held_through'] );
		$this->assertSame( array( '1-1 quarantine' ), $this->statuses() );
		$this->assertSame( 2, $this->store->rows[1]['attempts'], 'a retried rejection counts attempts on one row' );
		$this->assertSame( 'rejected', $second['status'] );
	}

	public function test_uploads_that_do_not_match_their_headers_are_rejected_with_a_reason(): void {
		$text = self::jsonl( array( self::turn( 'one' ), self::turn( 'two' ) ) );

		$this->assertSame( 'sha256_mismatch', $this->send( $text, 1, array( 'sha256' => hash( 'sha256', 'other' ) ) )['reason'] );
		$this->assertSame( 'line_count_mismatch', $this->send( $text, 1, array( 'last_line' => 3 ) )['reason'] );
		$this->assertSame( 'not_gzip', $this->send( $text, 1, array( 'body' => $text ) )['reason'] );
		$this->assertSame( 'chunk_too_large', $this->send( $text, 1, array( 'body' => str_repeat( 'z', Capture::MAX_GZIP_BYTES + 1 ) ) )['reason'] );
		$this->assertSame( 0, $this->store->held_through( 100 ) );
	}

	public function test_an_oversize_declaration_holds_its_range_as_a_visible_gap(): void {
		$this->send( self::jsonl( array( self::turn( 'one' ) ) ), 1 );

		$result = $this->send(
			'',
			2,
			array(
				'body'           => null,
				'oversize_bytes' => 40 * 1024 * 1024,
				'last_line'      => 2,
				'sha256'         => str_repeat( 'b', 64 ),
			)
		);

		$this->assertSame( 'oversize', $result['status'] );
		$this->assertSame( 2, $result['held_through'], 'the hook moves on; status lists the gap' );
		$this->assertSame( 'line_too_large', $this->store->rows[2]['reason'] );
		$this->assertSame( 40 * 1024 * 1024, $this->store->rows[2]['bytes'] );
		$this->assertNull( $this->store->text( 2 ) );
	}

	public function test_secrets_are_redacted_inside_json_strings_and_clean_lines_keep_their_bytes(): void {
		$key   = 'sk-ant-api03-' . str_repeat( 'Ab3', 10 );
		$dirty = array(
			'type'      => 'assistant',
			'timestamp' => '2026-11-04T09:00:00Z',
			'message'   => array(
				'content' => array(
					array(
						'type'  => 'tool_use',
						'name'  => 'Bash',
						'input' => array( 'command' => "export ANTHROPIC_API_KEY={$key}\necho ok" ),
					),
				),
			),
		);
		$clean = '{"type":"user","path":"a\/b","message":{"role":"user","content":"Use the staging site."}}';
		$text  = $clean . "\n" . json_encode( $dirty, JSON_UNESCAPED_SLASHES ) . "\n";

		$result = $this->send( $text, 1 );
		$stored = Capture::lines( (string) $this->store->text( $result['chunk_id'] ) );

		$this->assertSame( $clean, $stored[0], 'escaped slashes and all: a line without secrets is untouched' );
		$this->assertStringNotContainsString( $key, $stored[1] );
		$this->assertStringContainsString( '[REDACTED:', $stored[1] );
		$this->assertIsObject( json_decode( $stored[1] ), 'the redacted line is still JSON' );
		$this->assertSame( 2, $result['redactions'], 'the key and the env assignment' );
		$this->assertSame( 2, $this->meta[ $result['capture_id'] ][ Model::meta_key( 'redactions' ) ] );
		$this->assertSame( hash( 'sha256', $text ), $this->store->rows[1]['sha256'], 'identity is the hash of what the hook sent' );
	}

	public function test_the_hook_failure_report_is_kept_on_the_capture(): void {
		$result = $this->send(
			self::jsonl( array( self::turn( 'one' ) ) ),
			1,
			array(
				'failed_attempts' => 3,
				'first_failure'   => '2026-11-04T07:00:00Z',
			)
		);

		$capture = $result['capture_id'];
		$this->assertSame( 3, $this->meta[ $capture ][ Model::meta_key( 'failed_attempts' ) ] );
		$gap = json_decode( (string) $this->meta[ $capture ][ Model::meta_key( 'last_gap' ) ], true );
		$this->assertSame( 3, $gap['attempts'] );
		$this->assertSame( '2026-11-04T07:00:00Z', $gap['first_failure'] );
	}

	public function test_malformed_requests_are_refused_before_anything_is_written(): void {
		$text = self::jsonl( array( self::turn( 'one' ) ) );

		$this->assertSame( 'wpmem_capture_harness', $this->send( $text, 1, array( 'harness' => 'other' ) )->get_error_code() );
		$this->assertSame( 'wpmem_capture_session', $this->send( $text, 1, array( 'session_id' => '../etc/passwd' ) )->get_error_code() );
		$this->assertSame( 'wpmem_capture_range', $this->send( $text, 1, array( 'first_line' => 0 ) )->get_error_code() );
		$this->assertSame( 'wpmem_capture_sha256', $this->send( $text, 1, array( 'sha256' => 'abc' ) )->get_error_code() );
		$this->assertSame( 'wpmem_capture_body', $this->send( $text, 1, array( 'body' => null ) )->get_error_code() );
		$this->assertSame( array(), $this->posts );
	}

	public function test_inflate_refuses_a_truncated_stream(): void {
		$gzip = (string) gzencode( str_repeat( 'line of text ', 1000 ) );

		$this->assertSame( 'not_gzip', Capture::inflate( substr( $gzip, 0, (int) ( strlen( $gzip ) / 2 ) ) )->get_error_code() );
		$this->assertSame( str_repeat( 'line of text ', 1000 ), Capture::inflate( $gzip ) );
	}
}
