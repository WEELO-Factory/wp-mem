<?php
/**
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem\Tests\Unit;

use Brain\Monkey\Functions;
use RuntimeException;
use WP_CLI;
use WP_Error;
use WpMem\Abilities;
use WpMem\Capture;
use WpMem\Cli;
use WpMem\Dream\Runner;
use WpMem\Model;
use WpMem\Tests\Support\InMemoryChunkStore;
use WpMem\Tests\Support\InMemoryUnitStore;
use WpMem\Tests\TestCase;

final class CliTest extends TestCase {

	/** @var list<mixed> Inputs the fake ability received. */
	private array $calls = array();

	protected function setUp(): void {
		parent::setUp();
		WP_CLI::reset();
		$this->calls = array();
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'wp_json_encode' )->alias( static fn ( $value, int $flags = 0 ) => json_encode( $value, $flags ) );
	}

	private function ability_returning( mixed $result ): void {
		$calls   = &$this->calls;
		$ability = new class( $result, $calls ) {
			/** @param list<mixed> $calls */
			public function __construct( private mixed $result, private array &$calls ) {}
			public function execute( mixed $input = null ): mixed {
				$this->calls[] = $input;
				return $this->result;
			}
		};
		Functions\when( 'wp_get_ability' )->justReturn( $ability );
	}

	protected function tearDown(): void {
		Runner::use( null );
		Capture::use( null );
		parent::tearDown();
	}

	/**
	 * A runner over empty in-memory stores that records what it was asked to do.
	 *
	 * @param list<string> $log
	 */
	private static function runner( array &$log ): Runner {
		return new Runner(
			new InMemoryChunkStore(),
			new InMemoryUnitStore(),
			static function () use ( &$log ): array {
				$log[] = 'extract';
				return array();
			},
			static function ( string $day ) use ( &$log ): array {
				$log[] = 'summarize ' . $day;
				return array( 'status' => 'quiet' );
			}
		);
	}

	private function run_verb( string $name, array $assoc_args, string $stdin = '' ): void {
		Cli::run( $name, Abilities::definitions()[ $name ], $assoc_args, static fn (): string => $stdin );
	}

	public function test_one_command_per_ability_with_a_synopsis_from_its_schema(): void {
		Cli::register();

		$verbs = array_map( static fn ( string $name ): string => 'memory ' . substr( $name, strlen( 'memory/' ) ), array_keys( Abilities::definitions() ) );
		$this->assertSame( $verbs, array_slice( array_keys( WP_CLI::$commands ), 0, count( $verbs ) ), 'one command per ability, in registry order' );
		$this->assertContains( 'memory capture', $verbs );
		$get = WP_CLI::$commands['memory get'][1]['synopsis'];
		$this->assertSame( array( 'type' => 'assoc', 'name' => 'id', 'optional' => false, 'description' => 'id' ), $get[0] );
		$remember = array_column( WP_CLI::$commands['memory remember'][1]['synopsis'], null, 'name' );
		$this->assertTrue( $remember['content']['optional'], 'content may come from stdin' );
		$this->assertContains( 'decision', $remember['kind']['options'] );
		$this->assertArrayHasKey( 'format', $remember );
	}

	public function test_an_agent_verb_without_a_user_is_refused_before_anything_runs(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\expect( 'wp_get_ability' )->never();

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'wp memory get needs --user: run it as wp --user=<agent user> memory get' );

		$this->run_verb( 'memory/get', array( 'id' => '12' ) );
	}

	public function test_options_are_coerced_to_the_schema_types_and_the_reply_is_json(): void {
		$this->ability_returning(
			array(
				'id'      => 12,
				'content' => "Plain\n",
			)
		);

		$this->run_verb( 'memory/get', array( 'id' => '12' ) );

		$this->assertSame( array( array( 'id' => 12 ) ), $this->calls );
		$this->assertSame(
			array(
				'id'      => 12,
				'content' => "Plain\n",
			),
			json_decode( WP_CLI::$lines[0], true )
		);
	}

	public function test_content_dash_reads_the_markdown_from_stdin(): void {
		$this->ability_returning(
			array(
				'id'     => 3,
				'status' => 'inserted',
			)
		);

		$this->run_verb(
			'memory/remember',
			array(
				'content'    => '-',
				'importance' => '4',
				'confidence' => '0.9',
			),
			"# From stdin\nbody\n"
		);

		$this->assertSame(
			array(
				'content'    => "# From stdin\nbody\n",
				'importance' => 4,
				'confidence' => 0.9,
			),
			$this->calls[0]
		);
	}

	public function test_an_unknown_option_is_refused(): void {
		$this->ability_returning( array() );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'wp memory get has no --space option.' );

		$this->run_verb(
			'memory/get',
			array(
				'id'    => '1',
				'space' => 'shared',
			)
		);
	}

	public function test_an_ability_error_becomes_a_cli_error_with_its_code(): void {
		$this->ability_returning( new WP_Error( 'wpmem_not_found', 'No memory has that id.' ) );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'wpmem_not_found: No memory has that id.' );

		$this->run_verb( 'memory/get', array( 'id' => '999' ) );
	}

	public function test_the_skill_prints_raw_markdown_unless_json_is_asked_for(): void {
		$this->ability_returning( "---\nname: wp-mem\n---\n" );

		$this->run_verb( 'memory/skill', array() );
		$this->run_verb( 'memory/skill', array( 'format' => 'json' ) );

		$this->assertSame( "---\nname: wp-mem\n---\n", WP_CLI::$lines[0] );
		$this->assertSame( '"---\nname: wp-mem\n---\n"', WP_CLI::$lines[1] );
		$this->assertSame( array( null, null ), $this->calls, 'a resource ability runs without input' );
	}

	public function test_a_missing_abilities_api_is_reported_plainly(): void {
		Functions\when( 'wp_get_ability' )->justReturn( null );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'The ability memory/get is not registered.' );

		$this->run_verb( 'memory/get', array( 'id' => '1' ) );
	}
	public function test_owner_commands_refuse_a_user_without_manage_options(): void {
		Functions\when( 'current_user_can' )->justReturn( false );

		foreach ( array( 'dream', 'status', 'capture_export' ) as $command ) {
			try {
				Cli::$command( array( '1' ), array() );
				$this->fail( "{$command} ran for an agent" );
			} catch ( RuntimeException $error ) {
				$this->assertStringContainsString( 'is an owner command: run it as wp --user=<an administrator> memory ', $error->getMessage() );
			}
		}
	}

	public function test_dream_runs_the_due_work_one_day_or_stage_1_alone(): void {
		Functions\when( 'current_user_can' )->alias( static fn ( string $cap ): bool => 'manage_options' === $cap );
		Functions\stubs(
			array(
				'wp_timezone'   => new \DateTimeZone( 'UTC' ),
				'get_option'    => array(),
				'update_option' => true,
			)
		);
		$log = array();
		Runner::use( self::runner( $log ) );

		Cli::dream( array(), array( 'day' => '2026-11-03' ) );
		$this->assertSame( array( 'summarize 2026-11-03' ), $log );
		$this->assertSame( '2026-11-03', json_decode( WP_CLI::$lines[0], true )['day'] );

		Cli::dream( array(), array( 'stage1' => true ) );
		$this->assertSame( array( 'units' => array(), 'budget_exceeded' => array() ), json_decode( WP_CLI::$lines[1], true ) );

		Cli::dream( array(), array( 'due' => true ) );
		$this->assertCount( 4, $log, 'the due run checks the last three closed days' );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( '--day must be a date as YYYY-MM-DD.' );
		Cli::dream( array(), array( 'day' => '2026-13-40' ) );
	}

	public function test_capture_export_prints_lines_in_order_with_placeholders_for_oversize_ones(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_post_meta' )->justReturn( 'capture' );
		$store = new InMemoryChunkStore();
		$store->insert( array( 'capture_id' => 9, 'seq' => 2, 'first_line' => 3, 'last_line' => 3, 'status' => 'oversize', 'bytes' => 40000000, 'reason' => 'line_too_large' ) );
		$store->insert( array( 'capture_id' => 9, 'seq' => 1, 'first_line' => 1, 'last_line' => 2, 'status' => 'stored' ), "{\"n\":1}\n{\"n\":2}\n" );
		$store->insert( array( 'capture_id' => 9, 'seq' => 3, 'first_line' => 2, 'last_line' => 2, 'status' => 'conflict' ), "{\"n\":\"other\"}\n" );
		Capture::use( new Capture( $store ) );

		Cli::capture_export( array( '9' ), array() );

		$this->assertSame( array( "{\"n\":1}\n{\"n\":2}", '{"wpmem":"oversize","line":3,"bytes":40000000,"reason":"line_too_large"}' ), WP_CLI::$lines, 'conflict rows are not part of the transcript' );
	}

	public function test_capture_export_refuses_a_post_that_is_not_a_capture(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_post_meta' )->justReturn( 'decision' );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( '12 is not a capture.' );

		Cli::capture_export( array( '12' ), array() );
	}
}
