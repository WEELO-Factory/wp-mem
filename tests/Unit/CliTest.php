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
use WpMem\Cli;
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
		$this->expectExceptionMessage( 'wp memory get needs --user=<agent user>' );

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
}
