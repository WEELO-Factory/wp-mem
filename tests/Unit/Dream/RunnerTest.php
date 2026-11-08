<?php
/**
 * The runner over in-memory stores, with stage 1 and the daily as recorders.
 *
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem\Tests\Unit\Dream;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use DateTimeImmutable;
use DateTimeZone;
use WP_Error;
use WpMem\Dream\Runner;
use WpMem\Model;
use WpMem\Tests\Support\InMemoryChunkStore;
use WpMem\Tests\Support\InMemoryUnitStore;
use WpMem\Tests\TestCase;
use WpMem\Tests\Unit\TranscriptTest;
use WpMem\Transcript;

final class RunnerTest extends TestCase {

	private InMemoryChunkStore $chunks;

	private InMemoryUnitStore $units;

	/** @var list<array{unit: array<string, mixed>, parts: list<array<string, mixed>>, context: list<array<string, mixed>>}> */
	private array $extracted = array();

	/** @var list<array<string, mixed>|WP_Error> Queued stage-1 results; empty means success. */
	private array $extract_results = array();

	/** @var list<array{0: string, 1: int, 2: bool}> */
	private array $summarized = array();

	/** @var array<string, list<array<string, mixed>>> Day => queued daily results; none means inserted. */
	private array $summarize_results = array();

	/** @var array<string, mixed> */
	private array $options = array();

	/** @var list<int> What the retire lookup finds. */
	private array $earlier_outputs = array();

	/** @var list<array<string, mixed>> */
	private array $post_updates = array();

	/** @var array<int, array<string, mixed>> Post id => meta that differs from the default capture's. */
	private array $capture_meta = array();

	/** @var array<int, string> Post id => status, for the memories get_post returns. */
	private array $statuses = array();

	protected function setUp(): void {
		parent::setUp();
		$this->chunks          = new InMemoryChunkStore();
		$this->units           = new InMemoryUnitStore();
		$this->extracted       = array();
		$this->extract_results = array();
		$this->summarized      = array();
		$this->summarize_results = array();
		$this->options         = array();
		$this->earlier_outputs = array();
		$this->post_updates    = array();
		$this->capture_meta    = array();
		$this->statuses        = array();

		$lines = TranscriptTest::fixture( 'claude-code' );
		$this->chunk( 42, 1, array_slice( $lines, 0, 10 ) );
		$this->chunk( 42, 11, array_slice( $lines, 10 ) );

		$meta = array(
			Model::meta_key( 'harness' )     => Transcript::CLAUDE_CODE,
			Model::meta_key( 'session_id' )  => '0f5c2a9e-7b1d-4c3e-9a8f-1d2e3f4a5b6c',
			Model::meta_key( 'source' )      => 'hook',
			Model::meta_key( 'capture_key' ) => 'hook:claude-code:0f5c2a9e-7b1d-4c3e-9a8f-1d2e3f4a5b6c',
		);
		Functions\when( 'get_post_meta' )->alias( fn ( int $id, string $key ) => $this->capture_meta[ $id ][ $key ] ?? $meta[ $key ] ?? '' );
		Functions\when( 'delete_post_meta' )->alias(
			function ( int $id, string $key ): bool {
				$this->capture_meta[ $id ][ $key ] = '';
				return true;
			}
		);
		Functions\when( 'wp_timezone' )->justReturn( new DateTimeZone( 'Europe/Madrid' ) );
		Functions\when( 'wp_date' )->alias(
			static fn ( string $format, int $timestamp, DateTimeZone $timezone ): string => ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( $timezone )->format( $format )
		);
		Functions\when( 'wp_json_encode' )->alias( static fn ( $value ) => json_encode( $value ) );
		Functions\when( 'get_option' )->alias( fn ( string $name, $default = false ) => $this->options[ $name ] ?? $default );
		Functions\when( 'update_option' )->alias(
			function ( string $name, $value ): bool {
				$this->options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'get_posts' )->alias( fn ( array $args ): array => isset( $args['meta_query'][0]['key'] ) && Model::meta_key( 'dream_unit' ) === $args['meta_query'][0]['key'] ? $this->earlier_outputs : array() );
		Functions\when( 'wp_update_post' )->alias(
			function ( array $postarr ): int {
				$this->post_updates[] = $postarr;
				return (int) $postarr['ID'];
			}
		);
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'get_post_status' )->justReturn( 'publish' );
	}

	/**
	 * @param list<string> $lines
	 */
	private function chunk( int $capture_id, int $first, array $lines ): void {
		$this->chunks->insert(
			array(
				'capture_id'  => $capture_id,
				'seq'         => $this->chunks->next_seq( $capture_id ),
				'first_line'  => $first,
				'last_line'   => $first + count( $lines ) - 1,
				'status'      => 'stored',
				'created_gmt' => '2026-11-04 08:40:00',
			),
			implode( "\n", $lines ) . "\n"
		);
	}

	private function runner( ?\Closure $ready = null ): Runner {
		return new Runner(
			$this->chunks,
			$this->units,
			function ( array $unit, array $parts, array $context ): array|WP_Error {
				$this->extracted[] = array(
					'unit'    => $unit,
					'parts'   => $parts,
					'context' => $context,
				);
				return array_shift( $this->extract_results ) ?? array(
					'memory_ids' => array( 900 + count( $this->extracted ) ),
					'dropped'    => 0,
					'model'      => 'claude-haiku-5-5',
					'tokens_in'  => 1000,
					'tokens_out' => 200,
					'cost_usd'   => null,
					'input_hash' => str_repeat( 'a', 64 ),
				);
			},
			function ( string $day, int $budget, bool $accept_loss = false ): array {
				$this->summarized[] = array( $day, $budget, $accept_loss );
				$queued = $this->summarize_results[ $day ] ?? array();
				$result = array_shift( $queued );
				$this->summarize_results[ $day ] = $queued;
				return $result ?? array(
					'status'     => 'inserted',
					'id'         => 700,
					'inputs'     => 3,
					'tokens_in'  => 3000,
					'tokens_out' => 400,
					'model'      => 'claude-sonnet-5-5',
					'cost_usd'   => null,
					'input_hash' => str_repeat( 'b', 64 ),
				);
			},
			$ready
		);
	}

	/**
	 * @return list<string>
	 */
	private function unit_ranges(): array {
		return array_map( static fn ( array $call ): string => $call['unit']['day'] . ' ' . $call['unit']['first_line'] . '-' . $call['unit']['last_line'], $this->extracted );
	}

	public function test_stage_1_cuts_units_at_day_boundaries_in_the_sites_timezone(): void {
		$report = $this->runner()->stage1();

		$this->assertSame( array( '2026-11-03 1-10', '2026-11-04 11-16' ), $this->unit_ranges() );
		$this->assertSame( array( 'done', 'done' ), array_column( $report['units'], 'status' ) );
		$this->assertSame( 'hook', $this->extracted[0]['unit']['source'] );
		$this->assertSame( 1, $this->extracted[0]['unit']['unit_id'] );
		$this->assertSame( 2, $this->extracted[0]['parts'][0]['line'] );
		$this->assertSame( array( 2, 3, 4, 5 ), array_values( array_unique( array_column( $this->extracted[1]['context'], 'line' ) ) ), 'the tail of the day before is context' );
		$this->assertSame( array( 42 => 16 ), $this->units->digested_by_capture() );
		$this->assertSame( 'done', $this->units->rows[1]['status'] );
		$this->assertSame( '[901]', $this->units->rows[1]['output_ids'] );
		$this->assertSame( 1000, $this->units->tokens_on( 'extract', '2026-11-03' ) );
	}

	public function test_a_capture_a_backfill_holds_waits_for_the_owners_release(): void {
		$this->capture_meta[42] = array( Model::meta_key( 'hold' ) => 'backfill' );
		$runner                 = $this->runner();

		$this->assertSame( array(), $runner->stage1()['units'] );
		$this->assertSame( array(), $runner->overdue( strtotime( '2026-11-10T12:00:00Z' ) ), 'a held capture is not a backlog' );
		$this->assertSame( array( 42 ), array_column( $runner->held_for_review(), 'capture_id' ) );
		$this->assertSame( array(), $runner->status()['attention'] );

		$this->assertSame( array( 42 ), $runner->release() );
		$runner->stage1();
		$this->assertSame( array( '2026-11-03 1-10', '2026-11-04 11-16' ), $this->unit_ranges() );
	}

	public function test_days_before_the_backfill_window_are_digested_with_no_model_call(): void {
		$this->capture_meta[42] = array( Model::meta_key( 'dream_from' ) => '2026-11-04' );

		$report = $this->runner()->stage1();

		$this->assertSame( array( 'skipped', 'done' ), array_column( $report['units'], 'status' ) );
		$this->assertSame( array( '2026-11-04 11-16' ), $this->unit_ranges(), 'only the window is read by the model' );
		$this->assertSame( 10, $this->units->rows[1]['last_line'] );
		$this->assertStringStartsWith( 'before_window', (string) $this->units->rows[1]['error'] );
		$this->assertSame( 0, $this->units->tokens_on( 'extract', '2026-11-03' ) );
	}

	public function test_stage_1_reads_units_in_the_order_they_happened_across_captures(): void {
		$turn = static fn ( string $time, string $text ): string => (string) json_encode(
			array(
				'type'         => 'user',
				'promptSource' => 'typed',
				'timestamp'    => $time,
				'message'      => array(
					'role'    => 'user',
					'content' => $text,
				),
			)
		);
		// Capture 42 holds 2026-11-03 23:00 and 2026-11-04 09:30, Madrid time.
		$this->chunk( 43, 1, array( $turn( '2026-11-03T22:30:00Z', 'Deploy from the deploy branch.' ), $turn( '2026-11-04T07:00:00Z', 'No: deploy from the build repository.' ) ) );

		$report = $this->runner()->stage1();

		$this->assertSame(
			array( '42 2026-11-03 1-10', '43 2026-11-03 1-1', '43 2026-11-04 2-2', '42 2026-11-04 11-16' ),
			array_map( static fn ( array $call ): string => $call['unit']['capture_id'] . ' ' . $call['unit']['day'] . ' ' . $call['unit']['first_line'] . '-' . $call['unit']['last_line'], $this->extracted ),
			'a later reversal in one session is read after the earlier statement in another'
		);
		$this->assertCount( 4, $report['units'] );
		$this->assertSame( array( 42 => 16, 43 => 2 ), $this->units->digested_by_capture() );
	}

	public function test_a_failed_unit_ends_the_run_so_nothing_later_is_read_before_it(): void {
		$this->chunk( 43, 1, array( '{"type":"user","promptSource":"typed","timestamp":"2026-11-04T07:00:00Z","message":{"role":"user","content":"Later."}}' ) );
		$this->extract_results = array( new WP_Error( 'prompt_network_error', 'timeout' ) );
		$runner                = $this->runner();

		$first = $runner->stage1();
		$this->assertSame( array( 'failed' ), array_column( $first['units'], 'status' ) );

		$runner->stage1();
		$this->assertSame( array( '2026-11-03 1-10', '2026-11-03 1-10', '2026-11-04 1-1', '2026-11-04 11-16' ), $this->unit_ranges(), 'the next run retries the earliest unit first' );
	}

	public function test_units_record_the_plugins_token_estimate_beside_the_providers(): void {
		$this->runner()->stage1();

		$this->assertGreaterThan( 0, $this->units->rows[1]['est_tokens'] );
		$this->assertSame( 1000, $this->units->rows[1]['tokens_in'] );
	}

	public function test_lines_with_nothing_to_read_add_no_unit_to_the_estimate(): void {
		$this->chunk( 43, 1, array( '{"type":"summary","summary":"An untimed line"}', '{"type":"queue-operation","operation":"enqueue"}' ) );

		$estimate = $this->runner()->token_estimate();

		$this->assertArrayNotHasKey( 'undated', $estimate['days'] );
		$this->assertSame( 2, $estimate['total']['units'], 'only capture 42\'s two days' );
	}

	public function test_the_token_estimate_counts_what_stage_1_has_not_read_held_backfills_included(): void {
		$this->capture_meta[42] = array(
			Model::meta_key( 'hold' )       => 'backfill',
			Model::meta_key( 'dream_from' ) => '2026-11-04',
		);

		$estimate = $this->runner()->token_estimate();

		$this->assertSame( array( '2026-11-04' ), array_keys( $estimate['days'] ), 'days before the window are never dreamed, and lines with nothing to read cost nothing' );
		$this->assertSame( array( 'captures' => 1, 'lines' => 10 ), $estimate['before_window'] );
		$day = $estimate['days']['2026-11-04'];
		$this->assertGreaterThan( 0, $day['est_tokens'] );
		$this->assertSame( (int) round( $day['est_tokens'] * Runner::DEFAULT_TOKEN_RATIO ), $day['tokens_in'] );
		$this->assertSame( Runner::DEFAULT_OUTPUT_PER_UNIT, $day['tokens_out'] );
		$this->assertFalse( $day['over_budget'] );
		$this->assertSame( 'default, measured on 2026-11-06', $estimate['ratio_source'] );
		$this->assertSame( array(), $this->extracted, 'estimating calls no model' );
	}

	/**
	 * Memories 64 and 901 as get_post and the meta functions see them, with their statuses.
	 */
	private function memories(): void {
		$this->capture_meta[64]  = array( Model::meta_key( 'valid_from' ) => '2026-11-01T09:00:00Z' );
		$this->capture_meta[901] = array( Model::meta_key( 'valid_from' ) => '2026-11-03T22:00:00Z' );
		$this->statuses          = array(
			64  => 'publish',
			901 => 'publish',
		);
		Functions\when( 'get_post' )->alias( fn ( int $id ) => isset( $this->statuses[ $id ] ) ? new \WP_Post( array( 'ID' => $id, 'post_status' => $this->statuses[ $id ] ) ) : null );
		Functions\when( 'update_post_meta' )->alias(
			function ( int $id, string $key, $value ): bool {
				$this->capture_meta[ $id ][ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'wp_update_post' )->alias(
			function ( array $postarr ): int {
				$this->post_updates[] = $postarr;
				if ( isset( $postarr['post_status'] ) ) {
					$this->statuses[ (int) $postarr['ID'] ] = $postarr['post_status'];
				}
				return (int) $postarr['ID'];
			}
		);
	}

	public function test_a_supersession_is_recorded_then_made_as_the_unit_commits(): void {
		$this->memories();
		$this->extract_results = array(
			array(
				'memory_ids'     => array( 901 ),
				'dropped'        => 0,
				'model'          => 'claude-haiku-5-5',
				'tokens_in'      => 1000,
				'tokens_out'     => 200,
				'cost_usd'       => null,
				'input_hash'     => str_repeat( 'a', 64 ),
				'supersessions'  => array(
					array(
						'earlier' => 64,
						'later'   => 901,
					),
				),
				'contradictions' => 0,
			),
		);

		$report = $this->runner()->stage1();

		$this->assertSame( 1, $report['units'][0]['superseded'] );
		$this->assertSame( 'superseded', $this->statuses[64] );
		$this->assertSame( '2026-11-03T22:00:00Z', $this->capture_meta[64][ Model::meta_key( 'valid_until' ) ], 'valid until the later memory\'s own time' );
		$this->assertSame( 901, $this->capture_meta[64][ Model::meta_key( 'superseded_by' ) ] );
		$this->assertSame( 64, $this->capture_meta[901][ Model::meta_key( 'supersedes' ) ] );
		$changes = json_decode( (string) $this->units->rows[1]['changes'], true );
		$this->assertSame( 'publish', $changes[0]['prior_status'], 'the unit row keeps what it replaced' );
		$this->assertSame( 'done', $this->units->rows[1]['status'] );
	}

	public function test_a_memory_is_superseded_once_by_the_strongest_later_memory(): void {
		$this->memories();
		$this->statuses[902]                                        = 'publish';
		$this->capture_meta[901][ Model::meta_key( 'content_origin' ) ] = 'tool_output';
		$this->capture_meta[902]                                     = array(
			Model::meta_key( 'content_origin' ) => 'user_said',
			Model::meta_key( 'valid_from' )     => '2026-11-03T22:01:00Z',
		);
		$this->extract_results = array(
			array(
				'memory_ids'     => array( 901, 902 ),
				'dropped'        => 0,
				'model'          => 'claude-haiku-5-5',
				'tokens_in'      => 1000,
				'tokens_out'     => 200,
				'cost_usd'       => null,
				'input_hash'     => str_repeat( 'a', 64 ),
				'supersessions'  => array(
					array( 'earlier' => 64, 'later' => 901 ),
					array( 'earlier' => 64, 'later' => 902 ),
				),
				'contradictions' => 0,
			),
		);

		$report = $this->runner()->stage1();

		$this->assertSame( 1, $report['units'][0]['superseded'] );
		$this->assertSame( 902, $this->capture_meta[64][ Model::meta_key( 'superseded_by' ) ], 'Paolo\'s words over a tool observation' );
		$this->assertArrayNotHasKey( Model::meta_key( 'supersedes' ), $this->capture_meta[901] );
	}

	public function test_a_unit_that_died_after_its_changes_is_undone_before_it_runs_again(): void {
		$this->memories();
		$dead = $this->units->claim( 'extract', 42, '2026-11-03', 1, 10, Runner::LEASE_SECONDS );
		$this->units->update(
			(int) $dead['id'],
			(string) $dead['lease_token'],
			array(
				'changes' => (string) json_encode(
					array(
						array(
							'earlier'             => 64,
							'later'               => 901,
							'valid_until'         => '2026-11-03T22:00:00Z',
							'prior_status'        => 'publish',
							'prior_valid_until'   => '',
							'prior_superseded_by' => 0,
							'prior_supersedes'    => 0,
						),
					)
				),
			)
		);
		// It made its change, then died before it was done.
		$this->statuses[64]                                          = 'superseded';
		$this->capture_meta[64][ Model::meta_key( 'superseded_by' ) ] = 901;
		$this->capture_meta[64][ Model::meta_key( 'valid_until' ) ]   = '2026-11-03T22:00:00Z';
		$this->capture_meta[901][ Model::meta_key( 'supersedes' ) ]   = 64;
		$this->earlier_outputs                                       = array( 901 );
		$this->units->now                                           += Runner::LEASE_SECONDS + 1;

		$this->runner()->stage1();

		$this->assertSame( 'publish', $this->statuses[64], 'the supersession it made is reverted (O3)' );
		$this->assertSame( 0, $this->capture_meta[64][ Model::meta_key( 'superseded_by' ) ] );
		$this->assertSame( '', $this->capture_meta[64][ Model::meta_key( 'valid_until' ) ] );
		$this->assertSame( 'retired', $this->statuses[901], 'what it wrote is retired, never deleted' );
		$this->assertSame( 2, $this->units->rows[1]['attempts'] );
		$this->assertSame( 'done', $this->units->rows[1]['status'] );
		$this->assertNull( $this->units->rows[1]['changes'], 'the re-run made no supersession of its own' );
	}

	public function test_a_revert_leaves_a_memory_a_later_unit_changed_since(): void {
		$this->memories();
		$dead = $this->units->claim( 'extract', 42, '2026-11-03', 1, 10, Runner::LEASE_SECONDS );
		$this->units->update( (int) $dead['id'], (string) $dead['lease_token'], array( 'changes' => (string) json_encode( array( array( 'earlier' => 64, 'later' => 901, 'valid_until' => '', 'prior_status' => 'publish', 'prior_valid_until' => '', 'prior_superseded_by' => 0, 'prior_supersedes' => 0 ) ) ) ) );
		$this->statuses[64]                                          = 'superseded';
		$this->capture_meta[64][ Model::meta_key( 'superseded_by' ) ] = 905;
		$this->units->now                                           += Runner::LEASE_SECONDS + 1;

		$this->runner()->stage1();

		$this->assertSame( 'superseded', $this->statuses[64] );
		$this->assertSame( 905, $this->capture_meta[64][ Model::meta_key( 'superseded_by' ) ] );
	}

	public function test_a_unit_for_a_closed_day_makes_the_day_dirty_and_the_next_due_run_dreams_it(): void {
		$runner = $this->runner();
		$runner->stage1();

		$this->assertSame( array( '2026-11-03', '2026-11-04' ), array_keys( $runner->dirty() ) );
		$this->assertSame( 'late_turns', $runner->dirty()['2026-11-03']['cause'] );

		$now    = ( new DateTimeImmutable( '2026-11-20 03:05:00', new DateTimeZone( 'Europe/Madrid' ) ) )->getTimestamp();
		$report = $runner->due( $now );

		$this->assertSame( array( '2026-11-03', '2026-11-04', '2026-11-17', '2026-11-18', '2026-11-19' ), array_column( $report['days'], 'day' ), 'a dirty day of any age, then the last three closed days' );
		$this->assertSame( array(), $runner->dirty(), 'a valid daily clears the mark' );
	}

	public function test_a_failed_daily_is_retried_once_then_waits_for_the_owner(): void {
		$runner = $this->runner();
		$runner->stage1();
		$this->options[ Runner::DIRTY_OPTION ] = array();
		$runner->mark_dirty( '2026-11-03', 'late_turns' );
		$this->summarize_results['2026-11-03'] = array(
			array( 'status' => 'quarantined', 'id' => 700, 'failures' => array( 'judge:decisions#1' ) ),
			array( 'status' => 'rejected', 'id' => 700, 'failures' => array( 'redream_loss: 3 of the 6 ids' ) ),
		);
		$now = ( new DateTimeImmutable( '2026-11-10 03:05:00', new DateTimeZone( 'Europe/Madrid' ) ) )->getTimestamp();

		$runner->due( $now );
		$this->assertSame( 1, $runner->dirty()['2026-11-03']['attempts'] );
		$runner->due( $now + DAY_IN_SECONDS );
		$third = $runner->due( $now + 2 * DAY_IN_SECONDS );

		$this->assertSame( 'waiting_for_owner', $third['days'][0]['status'] );
		$this->assertCount( 2, array_filter( $this->summarized, static fn ( array $call ): bool => '2026-11-03' === $call[0] ), 'one automatic retry, no more' );

		$owner = $runner->dream_day( '2026-11-03', $now + 3 * DAY_IN_SECONDS, true, true );
		$this->assertSame( 'inserted', $owner['status'] );
		$this->assertTrue( end( $this->summarized )[2], 'the owner may accept what the guard would reject' );
		$this->assertArrayNotHasKey( '2026-11-03', $runner->dirty() );
	}

	public function test_a_reset_capture_is_read_again_from_its_first_line(): void {
		$this->memories();
		$runner = $this->runner();
		$runner->stage1();
		$this->earlier_outputs = array( 901 );

		$report = $runner->reset( array( 42 ) );

		$this->assertSame( array( 42 => array( 'units' => 2, 'retired' => 2 ) ), $report, 'what the units wrote is retired, once per unit' );
		$this->assertSame( 'retired', $this->statuses[901] );
		$this->assertSame( array(), $this->units->digested_by_capture() );
		$this->assertSame( 'Digest pending: stage 1 has not read this session yet.', end( $this->post_updates )['post_content'] );

		$runner->stage1();
		$this->assertSame( array( '2026-11-03 1-10', '2026-11-04 11-16', '2026-11-03 1-10', '2026-11-04 11-16' ), $this->unit_ranges() );
		$this->assertSame( 1, $this->units->rows[1]['attempts'], 'a reset unit starts its attempts over' );
		$this->assertSame( 'done', $this->units->rows[1]['status'] );
	}

	public function test_a_later_run_continues_from_the_last_digested_line(): void {
		$runner = $this->runner();
		$runner->stage1();
		$this->assertSame( array(), $runner->stage1()['units'], 'nothing left' );

		$this->chunk( 42, 17, array( '{"type":"user","promptSource":"typed","timestamp":"2026-11-04T10:00:00Z","message":{"role":"user","content":"Ship it."}}' ) );
		$runner->stage1();

		$this->assertSame( array( '2026-11-03 1-10', '2026-11-04 11-16', '2026-11-04 17-17' ), $this->unit_ranges() );
	}

	public function test_a_failed_unit_blocks_its_capture_and_is_retried_after_retiring_its_output(): void {
		$this->extract_results = array( new WP_Error( 'prompt_network_error', 'timeout' ) );
		$runner                = $this->runner();

		$first = $runner->stage1();
		$this->assertSame( array( 'failed' ), array_column( $first['units'], 'status' ), 'the next unit waits' );
		$this->assertSame( 'prompt_network_error: timeout', $this->units->rows[1]['error'] );

		$this->earlier_outputs = array( 77 );
		$runner->stage1();

		$this->assertSame( 2, $this->units->rows[1]['attempts'] );
		$this->assertSame(
			array(
				'ID'          => 77,
				'post_status' => 'retired',
			),
			$this->post_updates[0],
			'what an earlier attempt wrote is retired, never deleted'
		);
		$this->assertSame( array( '2026-11-03 1-10', '2026-11-03 1-10', '2026-11-04 11-16' ), $this->unit_ranges() );
	}

	public function test_a_unit_that_keeps_failing_is_skipped_so_the_capture_moves_on(): void {
		$this->extract_results = array_fill( 0, 3, new WP_Error( 'wpmem_ai_json', 'not json' ) );
		$runner                = $this->runner();

		$runner->stage1();
		$runner->stage1();
		$runner->stage1();
		$fourth = $runner->stage1();

		$this->assertSame( array( 'skipped', 'done' ), array_column( $fourth['units'], 'status' ) );
		$this->assertSame( 'gave up after 3 failed attempts', $this->units->rows[1]['error'] );
		$this->assertCount( 4, $this->extracted, 'three failed attempts, then the next unit' );
	}

	public function test_a_unit_leased_by_another_run_is_not_run_twice(): void {
		$this->units->claim( 'extract', 42, '2026-11-03', 1, 10, Runner::LEASE_SECONDS );

		$report = $this->runner()->stage1();

		$this->assertSame( array( 'busy' ), array_column( $report['units'], 'status' ) );
		$this->assertSame( array(), $this->extracted );
	}

	public function test_an_expired_lease_is_taken_over(): void {
		$this->units->claim( 'extract', 42, '2026-11-03', 1, 10, Runner::LEASE_SECONDS );
		$this->units->now += Runner::LEASE_SECONDS + 1;

		$this->runner()->stage1();

		$this->assertSame( array( '2026-11-03 1-10', '2026-11-04 11-16' ), $this->unit_ranges() );
	}

	/**
	 * Another capture's done unit that spent $tokens on the day.
	 */
	private function spend( string $day, int $tokens ): void {
		$spent = $this->units->claim( 'extract', 7, $day, 1, 1, Runner::LEASE_SECONDS );
		$this->units->finish(
			(int) $spent['id'],
			(string) $spent['lease_token'],
			array(
				'status'    => 'done',
				'tokens_in' => $tokens,
			)
		);
	}

	public function test_the_stage_1_budget_stops_a_day_and_is_recorded(): void {
		$this->spend( '2026-11-03', Runner::STAGE1_BUDGET );

		$report = $this->runner()->stage1();

		$this->assertSame( array(), $this->extracted );
		$this->assertSame( array( '2026-11-03' ), $report['budget_exceeded'] );
		$mark = $this->options[ Runner::BUDGET_OPTION ]['2026-11-03'];
		$this->assertSame( array( 'extract', Runner::STAGE1_BUDGET, Runner::STAGE1_BUDGET ), array( $mark['stage'], $mark['tokens'], $mark['budget'] ) );
	}

	public function test_a_stopped_day_goes_on_once_the_owner_raises_the_budget_then_gets_its_daily(): void {
		$this->spend( '2026-11-03', Runner::STAGE1_BUDGET );
		$runner = $this->runner();

		$this->assertSame( 'budget_exceeded', $runner->dream_day( '2026-11-03' )['status'] );
		$this->assertSame( array(), $this->summarized, 'stage 2 never runs over a partial memory set' );

		Filters\expectApplied( 'wpmem_budget_stage1' )->andReturn( 2 * Runner::STAGE1_BUDGET );
		$runner->stage1();

		$this->assertSame( array( '2026-11-03 1-10', '2026-11-04 11-16' ), $this->unit_ranges() );
		$this->assertArrayNotHasKey( '2026-11-03', $this->options[ Runner::BUDGET_OPTION ] );
		$this->assertSame( 'inserted', $runner->dream_day( '2026-11-03' )['status'] );
	}

	public function test_a_daily_over_its_budget_is_tried_again_and_its_mark_lifted_once_it_fits(): void {
		$this->summarize_results['2026-11-03'] = array(
			array(
				'status' => 'budget_exceeded',
				'day'    => '2026-11-03',
				'inputs' => 400,
				'tokens' => 64000,
			),
		);
		$runner = $this->runner();

		$this->assertSame( 'budget_exceeded', $runner->dream_day( '2026-11-03' )['status'] );
		$mark = $this->options[ Runner::BUDGET_OPTION ]['2026-11-03'];
		$this->assertSame( array( 'daily', 64000, Runner::DAILY_BUDGET ), array( $mark['stage'], $mark['tokens'], $mark['budget'] ) );

		$this->assertSame( 'inserted', $runner->dream_day( '2026-11-03' )['status'] );
		$this->assertArrayNotHasKey( '2026-11-03', $this->options[ Runner::BUDGET_OPTION ] );
	}

	public function test_dreaming_a_day_digests_it_first_then_summarizes_it(): void {
		$runner = $this->runner();

		$report = $runner->dream_day( '2026-11-03' );

		$this->assertSame( array( '2026-11-03 1-10' ), $this->unit_ranges(), 'only that day is digested' );
		$this->assertSame( array( array( '2026-11-03', Runner::DAILY_BUDGET, false ) ), $this->summarized );
		$this->assertSame( 'inserted', $report['status'] );
		$this->assertSame( 700, $report['id'] );
		$daily = array_values( array_filter( $this->units->rows, static fn ( array $row ): bool => 'daily' === $row['stage'] ) )[0];
		$this->assertSame( 'done', $daily['status'] );
		$this->assertSame( 3000, $daily['tokens_in'] );

		$runner->dream_day( '2026-11-03' );
		$this->assertCount( 2, $this->summarized, 'a done daily unit can be claimed again for a re-dream' );
	}

	public function test_a_day_that_has_not_closed_gets_no_daily(): void {
		$today = ( new DateTimeImmutable( 'now', new DateTimeZone( 'Europe/Madrid' ) ) )->format( 'Y-m-d' );

		$report = $this->runner()->dream_day( $today );

		$this->assertSame( 'not_closed', $report['status'] );
		$this->assertSame( array(), $this->summarized );
	}

	public function test_a_re_dream_adds_its_tokens_to_what_the_day_already_cost(): void {
		$runner = $this->runner();
		$runner->dream_day( '2026-11-03' );
		$runner->dream_day( '2026-11-03' );

		$daily = array_values( array_filter( $this->units->rows, static fn ( array $row ): bool => 'daily' === $row['stage'] ) )[0];
		$this->assertSame( 6000, $daily['tokens_in'] );
		$this->assertSame( 2, $daily['attempts'] );
	}

	public function test_the_daily_waits_while_stage_1_has_a_backlog_for_the_day(): void {
		$this->extract_results = array( new WP_Error( 'prompt_network_error', 'timeout' ) );

		$report = $this->runner()->dream_day( '2026-11-03' );

		$this->assertSame( 'waiting_for_stage1', $report['status'] );
		$this->assertSame( array(), $this->summarized, 'stage 2 never runs over a partial memory set' );
	}

	public function test_the_due_run_checks_the_last_three_closed_days(): void {
		$now = ( new DateTimeImmutable( '2026-11-05 03:05:00', new DateTimeZone( 'Europe/Madrid' ) ) )->getTimestamp();

		$report = $this->runner()->due( $now );

		$this->assertSame( array( '2026-11-02', '2026-11-03', '2026-11-04' ), array_column( $report['days'], 'day' ) );
		$this->assertSame( array( '2026-11-02', '2026-11-03', '2026-11-04' ), array_column( $this->summarized, 0 ) );
		$this->assertSame( gmdate( 'Y-m-d\TH:i:s\Z', $now ), $this->options[ Runner::LAST_RUN_OPTION ] );
	}

	public function test_the_daily_event_is_the_next_0305_in_the_sites_timezone(): void {
		$madrid = new DateTimeZone( 'Europe/Madrid' );
		$early  = ( new DateTimeImmutable( '2026-11-04 02:00:00', $madrid ) )->getTimestamp();
		$late   = ( new DateTimeImmutable( '2026-11-04 04:00:00', $madrid ) )->getTimestamp();

		$this->assertSame( ( new DateTimeImmutable( '2026-11-04 03:05:00', $madrid ) )->getTimestamp(), Runner::next_daily_time( $early ) );
		$this->assertSame( ( new DateTimeImmutable( '2026-11-05 03:05:00', $madrid ) )->getTimestamp(), Runner::next_daily_time( $late ) );
	}

	public function test_both_events_are_scheduled_when_missing(): void {
		Functions\expect( 'wp_schedule_event' )->once()->with( \Mockery::type( 'int' ), Runner::INTERVAL, Runner::STAGE1_HOOK );
		Functions\expect( 'wp_schedule_single_event' )->once()->with( \Mockery::type( 'int' ), Runner::DAILY_HOOK );

		Runner::schedule();

		$this->assertSame( 900, Runner::schedules( array() )[ Runner::INTERVAL ]['interval'] );
	}

	public function test_status_lists_backlog_gaps_failures_and_the_week_of_dailies(): void {
		$this->extract_results = array( new WP_Error( 'prompt_network_error', 'timeout' ) );
		$runner                = $this->runner();
		$runner->stage1();

		$status = $runner->status( ( new DateTimeImmutable( '2026-11-04 12:00:00', new DateTimeZone( 'Europe/Madrid' ) ) )->getTimestamp() );

		$this->assertSame( 1, $status['captures'] );
		$this->assertSame( 16, $status['attention'][0]['held_through'] );
		$this->assertSame( 0, $status['attention'][0]['digested_through'] );
		$this->assertSame( '2026-11-04 08:40:00', $status['oldest_backlog_gmt'] );
		$this->assertSame( 'failed', $status['failed_units'][0]['status'] );
		$this->assertCount( 7, $status['dailies'] );
		$this->assertSame( 'quiet', $status['dailies'][0]['status'] );
		$this->assertSame( Runner::STAGE1_BUDGET, $status['budgets']['stage1'] );
		$this->assertSame( 2, $status['chunks']['stored']['rows'] );
		$this->assertSame( array( 'watermark' => null, 'uncovered' => array() ), $status['coverage'], 'a day without memories needs no daily' );
		$this->assertSame( array(), $status['daily_problems'] );
		$this->assertSame( array(), $status['contradictions'] );
		$this->assertSame( 0, $status['redactions'] );
		$this->assertSame( 1, $status['spent_today']['extract']['units'] );
		$this->assertArrayHasKey( 'dirty_days', $status );
	}

	public function test_without_a_model_stage_1_waits_and_spends_no_attempt(): void {
		$report = $this->runner( static fn (): bool => false )->stage1();

		$this->assertSame( 'no_model', $report['waiting'] );
		$this->assertSame( array(), $this->extracted );
		$this->assertSame( array(), $this->units->rows, 'no unit is claimed, so none can run out of attempts' );
	}

	public function test_without_a_model_a_day_with_work_gets_no_daily_attempt(): void {
		$report = $this->runner( static fn (): bool => false )->dream_day( '2026-11-03' );

		$this->assertSame( 'no_model', $report['status'] );
		$this->assertSame( array(), $this->summarized );
		$this->assertSame( array(), $this->units->rows );
	}

	public function test_the_model_is_asked_for_once_per_run_and_only_when_there_is_work(): void {
		$asked  = 0;
		$runner = $this->runner(
			static function () use ( &$asked ): bool {
				++$asked;
				return true;
			}
		);

		$runner->stage1();
		$runner->status();
		$this->assertSame( 1, $asked, 'one answer serves the whole run' );

		$idle = new Runner( new InMemoryChunkStore(), new InMemoryUnitStore(), static fn () => array(), static fn () => array(), static function () use ( &$asked ): bool {
			++$asked;
			return false;
		} );
		$this->assertSame( array(), $idle->stage1()['units'] );
		$this->assertSame( 1, $asked, 'an idle run asks nothing' );
	}

	public function test_status_and_packs_say_when_dreaming_is_off(): void {
		$now = strtotime( '2026-11-04 08:50:00 UTC' );

		$this->assertSame( Runner::DREAMING_OFF, $this->runner( static fn (): bool => false )->status( $now )['dreaming'] );
		$this->assertSame( array( Runner::DREAMING_OFF ), $this->runner( static fn (): bool => false )->overdue( $now ) );
		$this->assertSame( 'on', $this->runner()->status( $now )['dreaming'] );
	}

	public function test_a_stage_1_backlog_older_than_an_hour_makes_packs_overdue(): void {
		$now = strtotime( '2026-11-04 08:40:00 UTC' );

		$this->assertSame( array(), $this->runner()->overdue( $now + 600 ) );
		$this->assertSame( array( 'stage 1 is more than an hour behind' ), $this->runner()->overdue( $now + 2 * HOUR_IN_SECONDS ) );
	}
}
