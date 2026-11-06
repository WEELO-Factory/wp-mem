<?php
/**
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem\Tests\Unit;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use WP_Error;
use WpMem\AiClient;
use WpMem\Tests\TestCase;

final class AiClientTest extends TestCase {

	/** @var list<array{0: string, 1: array<int, mixed>}> */
	private array $calls = array();

	/** @var list<object|WP_Error> What generate_text_result returns, in order. */
	private array $replies = array();

	/** @var list<string> */
	private array $prompts = array();

	/** What the builder says about text generation. */
	public bool $supported = true;

	protected function setUp(): void {
		parent::setUp();
		$this->supported = true;
		$this->calls     = array();
		$this->replies = array();
		$this->prompts = array();
		Functions\when( 'wp_json_encode' )->alias( static fn ( $value ) => json_encode( $value ) );
		Functions\when( 'wp_ai_client_prompt' )->alias(
			function ( string $prompt ): object {
				$this->prompts[] = $prompt;
				$test            = $this;
				return new class( $test ) {
					public function __construct( private AiClientTest $test ) {}
					/** @param array<int, mixed> $arguments */
					public function __call( string $name, array $arguments ): mixed {
						if ( 'generate_text_result' === $name ) {
							return $this->test->next_reply();
						}
						if ( 'is_supported_for_text_generation' === $name ) {
							return $this->test->supported;
						}
						$this->test->record( $name, $arguments );
						return $this;
					}
				};
			}
		);
	}

	/** @param array<int, mixed> $arguments */
	public function record( string $name, array $arguments ): void {
		$this->calls[] = array( $name, $arguments );
	}

	public function next_reply(): object {
		return array_shift( $this->replies );
	}

	private static function reply( string $text, int $in = 1200, int $out = 300, string $model = 'claude-haiku-5-5' ): object {
		return new class( $text, $in, $out, $model ) {
			public function __construct( private string $text, private int $in, private int $out, private string $model ) {}
			public function toText(): string {
				return $this->text;
			}
			public function getTokenUsage(): object {
				return new class( $this->in, $this->out ) {
					public function __construct( private int $in, private int $out ) {}
					public function getPromptTokens(): int {
						return $this->in;
					}
					public function getCompletionTokens(): int {
						return $this->out;
					}
				};
			}
			public function getModelMetadata(): object {
				return new class( $this->model ) {
					public function __construct( private string $model ) {}
					public function getId(): string {
						return $this->model;
					}
				};
			}
		};
	}

	private static function client(): AiClient {
		return new class() extends AiClient {
			public int $pauses = 0;
			protected function pause( int $attempt ): void {
				++$this->pauses;
			}
		};
	}

	/** @return list<string> */
	private function call_names(): array {
		return array_column( $this->calls, 0 );
	}

	public function test_ready_asks_the_ai_client_whether_any_model_can_generate_text(): void {
		$this->replies[] = self::reply( '{}' );

		$this->assertTrue( self::client()->ready() );
		$this->supported = false;
		$this->assertFalse( self::client()->ready(), 'no connected provider' );
		$this->assertCount( 1, $this->replies, 'asking generates nothing' );
	}

	public function test_a_call_sends_the_system_instruction_the_schema_and_the_tier_preference(): void {
		$this->replies[] = self::reply( '{"digest":"ok","memories":[]}' );
		$schema          = array( 'type' => 'object' );

		$result = self::client()->json( 'You extract.', 'Lines.', $schema, AiClient::TIER_CHEAP, 2000 );

		$this->assertSame( array( 'digest' => 'ok', 'memories' => array() ), $result['data'] );
		$this->assertSame( 'claude-haiku-5-5', $result['model'] );
		$this->assertSame( 1200, $result['tokens_in'] );
		$this->assertSame( 300, $result['tokens_out'] );
		$this->assertNull( $result['cost_usd'], 'no prices ship with the plugin' );
		$this->assertSame( array( 'using_system_instruction', 'using_max_tokens', 'as_json_response', 'using_model_preference' ), $this->call_names() );
		$this->assertSame( array( 'You extract.' ), $this->calls[0][1] );
		$this->assertSame( array( 2000 ), $this->calls[1][1] );
		$this->assertSame( array( $schema ), $this->calls[2][1] );
		$this->assertSame( array( 'claude-haiku-5-5' ), $this->calls[3][1] );
	}

	public function test_a_transient_failure_is_retried_and_a_hard_one_is_not(): void {
		$client          = self::client();
		$this->replies[] = new WP_Error( 'prompt_upstream_server_error', 'overloaded', array( 'status' => 529 ) );
		$this->replies[] = new WP_Error( 'prompt_client_error', 'slow down', array( 'status' => 429 ) );
		$this->replies[] = self::reply( '{"a":1}' );

		$this->assertSame( array( 'a' => 1 ), $client->json( 's', 'p', array(), AiClient::TIER_MID )['data'] );
		$this->assertSame( 2, $client->pauses );

		$this->replies = array( new WP_Error( 'prompt_client_error', 'bad key', array( 'status' => 401 ) ), self::reply( '{"a":1}' ) );
		$this->assertSame( 'prompt_client_error', $client->json( 's', 'p', array(), AiClient::TIER_MID )->get_error_code() );
		$this->assertCount( 1, $this->replies, 'a 401 is not retried' );
	}

	public function test_a_reply_that_is_not_json_is_retried_then_reported(): void {
		$this->replies = array( self::reply( 'Sure! Here you go.' ), self::reply( 'still prose' ), self::reply( '[1,2]' ) );

		$this->assertSame( 'wpmem_ai_json', self::client()->json( 's', 'p', array(), AiClient::TIER_CHEAP )->get_error_code() );
	}

	public function test_without_a_json_capable_model_the_schema_moves_into_the_prompt(): void {
		$this->replies[] = new WP_Error( 'prompt_invalid_argument', 'No models found that support text_generation for this prompt.' );
		$this->replies[] = self::reply( "```json\n{\"a\":2}\n```" );

		$result = self::client()->json( 's', 'Lines.', array( 'type' => 'object' ), AiClient::TIER_CHEAP );

		$this->assertSame( array( 'a' => 2 ), $result['data'] );
		$this->assertStringContainsString( 'It must match this JSON schema:', $this->prompts[1] );
		$this->assertNotContains( 'as_json_response', array_slice( $this->call_names(), 4 ), 'the second attempt is plain text' );
	}

	public function test_decode_tolerates_fences_and_surrounding_prose_but_wants_an_object(): void {
		$this->assertSame( array( 'x' => 1 ), AiClient::decode( "```json\n{\"x\":1}\n```" ) );
		$this->assertSame( array( 'x' => 1 ), AiClient::decode( 'Here it is: {"x":1} Hope that helps.' ) );
		$this->assertNull( AiClient::decode( '[1,2,3]' ) );
		$this->assertNull( AiClient::decode( 'no json' ) );
	}

	public function test_cost_comes_from_configured_prices_only(): void {
		$this->assertNull( AiClient::cost( 'claude-haiku-5-5', 1000, 1000 ) );

		Filters\expectApplied( 'wpmem_model_prices' )->andReturn( array( 'm' => array( 'input' => 1.0, 'output' => 5.0 ) ) );
		$this->assertSame( 0.006, AiClient::cost( 'm', 1000, 1000 ) );
	}

	public function test_the_client_can_be_replaced_for_offline_runs(): void {
		$fake = self::client();
		Filters\expectApplied( 'wpmem_ai_client' )->andReturn( $fake );

		$this->assertSame( $fake, AiClient::make() );
	}
}
