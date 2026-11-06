<?php
/**
 * The daily summary against a replayed reply.
 *
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem\Tests\Unit\Dream;

use Brain\Monkey\Functions;
use DateTimeZone;
use WP_Post;
use WpMem\AiClient;
use WpMem\Dream\Daily;
use WpMem\Model;
use WpMem\Tests\Support\FakeAiClient;
use WpMem\Tests\TestCase;

final class DailyTest extends TestCase {

	private FakeAiClient $ai;

	/** @var array<int, WP_Post> */
	private array $posts = array();

	/** @var array<int, array<string, mixed>> */
	private array $meta = array();

	/** @var list<array<string, mixed>> */
	private array $saved = array();

	/** @var list<array{0: int, 1: mixed, 2: string}> */
	private array $terms = array();

	/** @var list<array{0: int, 1: string, 2: mixed}> */
	private array $added = array();

	private ?int $existing = null;

	protected function setUp(): void {
		parent::setUp();
		$this->ai       = new FakeAiClient();
		$this->saved    = array();
		$this->terms    = array();
		$this->added    = array();
		$this->existing = null;
		$this->memories();

		Functions\stubs(
			array(
				'wp_slash'         => static fn ( $value ) => $value,
				'delete_post_meta' => true,
			)
		);
		Functions\when( 'wp_timezone' )->justReturn( new DateTimeZone( 'Europe/Madrid' ) );
		Functions\when( 'wp_json_encode' )->alias( static fn ( $value ) => json_encode( $value ) );
		Functions\when( 'get_posts' )->alias( fn ( array $args ): array => 'ids' === ( $args['fields'] ?? '' ) ? ( null === $this->existing ? array() : array( $this->existing ) ) : array_values( $this->posts ) );
		Functions\when( 'get_post_meta' )->alias( fn ( int $id, string $key ) => $this->meta[ $id ][ $key ] ?? '' );
		Functions\when( 'wp_insert_post' )->alias(
			function ( array $postarr ): int {
				$this->saved[] = $postarr;
				return 700;
			}
		);
		Functions\when( 'wp_update_post' )->alias(
			function ( array $postarr ): int {
				$this->saved[] = $postarr;
				return (int) $postarr['ID'];
			}
		);
		Functions\when( 'wp_set_object_terms' )->alias(
			function ( int $id, $terms, string $taxonomy ): array {
				$this->terms[] = array( $id, $terms, $taxonomy );
				return array();
			}
		);
		Functions\when( 'add_post_meta' )->alias(
			function ( int $id, string $key, $value ): int {
				$this->added[] = array( $id, $key, $value );
				return 1;
			}
		);
	}

	private function memory( int $id, string $kind, string $origin, string $use_class, string $title, string $quote = '' ): void {
		$this->posts[ $id ] = new WP_Post(
			array(
				'ID'           => $id,
				'post_type'    => Model::POST_TYPE,
				'post_title'   => $title,
				'post_content' => $title . '.',
				'post_date'    => '2026-11-03 10:00:00',
			)
		);
		$this->meta[ $id ]  = array(
			Model::meta_key( 'kind' )           => $kind,
			Model::meta_key( 'content_origin' ) => $origin,
			Model::meta_key( 'use_class' )      => $use_class,
			Model::meta_key( 'quote' )          => $quote,
		);
	}

	private function memories(): void {
		$this->posts = array();
		$this->meta  = array();
		$this->memory( 201, 'decision', 'user_said', 'fact', 'Agents use WP-CLI over SSH first' );
		$this->memory( 202, 'guideline', 'user_said', 'constraint', 'Never name a branch master', 'never name a branch master' );
		$this->memory( 203, 'commitment', 'inferred', 'fact', 'Ship the capture hook on Friday' );
		$this->memory( 204, 'fact', 'tool_output', 'observation', "jupiter's disk is 92% full" );
		$this->memory( 205, 'guideline', 'inferred', 'constraint', 'Tests always run before a deploy' );
		$this->memory( 206, 'note', 'inferred', 'fact', 'Paolo prefers tea in the afternoon' );
	}

	/**
	 * @return array<string, mixed> The saved post's meta, unprefixed.
	 */
	private function saved_meta(): array {
		$meta = array();
		foreach ( $this->saved[0]['meta_input'] as $key => $value ) {
			$meta[ substr( $key, strlen( Model::META_PREFIX ) ) ] = $value;
		}
		return $meta;
	}

	public function test_the_daily_is_rendered_from_validated_bullets(): void {
		$this->ai->replies[] = FakeAiClient::fixture( 'daily-2026-11-03' );

		$result = ( new Daily( $this->ai ) )->summarize( '2026-11-03' );

		$this->assertSame( 'inserted', $result['status'] );
		$this->assertSame( 'mid', $this->ai->calls[0]['tier'] );
		$this->assertSame( AiClient::MAX_OUTPUT_TOKENS, $this->ai->calls[0]['max_tokens'] );
		$markdown = $this->saved[0]['post_content'];
		$this->assertSame( 'publish', $this->saved[0]['post_status'] );
		$this->assertStringStartsWith( "# Daily summary: 2026-11-03\n", $markdown );
		$this->assertSame( 9, substr_count( $markdown, "\n## " ), 'all nine sections, always' );
		$this->assertStringContainsString( "## Open questions\n\nnone\n", $markdown, 'an empty section says so' );
		$this->assertStringContainsString( '- Agents use WP-CLI over SSH first and MCP as the fallback. (user_said) [[m:201]]', $markdown );
		$this->assertStringContainsString( '- Branch naming: "never name a branch master". (user_said, constraint) [[m:202]]', $markdown );
		$this->assertStringContainsString( '- Tests always run before a deploy. (inferred) [[m:205]]', $markdown, 'a constraint without human provenance is lowered' );
		$this->assertStringContainsString( "## Commitments and deadlines\n\n- Ship the capture hook on Friday (inferred) [[m:203]]", $markdown, 'a commitment the model left out is added back' );
		$this->assertStringContainsString( "- jupiter's disk is 92% full. (tool_output, observation) [[m:204]]", $markdown );
		$this->assertStringContainsString( '- jupiter, sol, the wp-mem plugin. (tool_output, observation) [[m:201]] [[m:204]]', $markdown, 'the weakest provenance wins' );
		$this->assertStringEndsWith( "Expand for details about: the SSH door; branch naming; jupiter's disk.\n", $markdown );

		$this->assertSame( '2026-11-03 23:59:59', $this->saved[0]['post_date'] );
		$meta = $this->saved_meta();
		$this->assertSame( 'summary', $meta['kind'] );
		$this->assertSame( '2026-11-03', $meta['period'] );
		$this->assertSame( Daily::PROMPT_VERSION, $meta['prompt_version'] );
		$this->assertSame( 64, strlen( $meta['input_hash'] ) );
		$this->assertSame( 1, json_decode( $meta['validation'], true )['authority_lowered'] );
		$this->assertSame( 1, json_decode( $meta['validation'], true )['added_by_validator'] );
		$this->assertContains( array( 700, '2026-11-03', Model::PERIOD_TAXONOMY ), $this->terms );
		$this->assertCount( 6, array_filter( $this->added, static fn ( array $row ): bool => Model::meta_key( 'summarizes' ) === $row[1] ) );
	}

	public function test_supersessions_and_contradictions_of_the_day_are_listed_citing_both_memories(): void {
		$other = array(
			150 => array( 'Agents use MCP first', '2026-11-01 09:00:00', 'decision', 'inferred', 'superseded' ),
			122 => array( 'Ship on Thursday', '2026-11-01 09:00:00', 'commitment', 'user_said', 'publish' ),
			207 => array( 'Builds deploy from a branch', '2026-11-03 09:00:00', 'fact', 'inferred', 'superseded' ),
			301 => array( 'Builds deploy from the build repository', '2026-11-05 09:00:00', 'fact', 'inferred', 'publish' ),
		);
		$posts = array();
		foreach ( $other as $id => [ $title, $date, $kind, $origin, $status ] ) {
			$posts[ $id ]     = new WP_Post(
				array(
					'ID'           => $id,
					'post_type'    => Model::POST_TYPE,
					'post_title'   => $title,
					'post_content' => $title . '.',
					'post_date'    => $date,
					'post_status'  => $status,
				)
			);
			$this->meta[ $id ] = array(
				Model::meta_key( 'kind' )           => $kind,
				Model::meta_key( 'content_origin' ) => $origin,
				Model::meta_key( 'use_class' )      => 'fact',
			);
		}
		$this->meta[201][ Model::meta_key( 'supersedes' ) ]    = 150;
		$this->meta[203][ Model::meta_key( 'contradicts' ) ]   = 122;
		$this->meta[203][ Model::meta_key( 'contradiction' ) ] = 'weaker_provenance';
		$this->meta[207][ Model::meta_key( 'superseded_by' ) ] = 301;
		Functions\when( 'get_post' )->alias( static fn ( int $id ) => $posts[ $id ] ?? null );
		Functions\when( 'get_posts' )->alias(
			fn ( array $args ): array => 'ids' === ( $args['fields'] ?? '' ) ? array() : ( 'superseded' === ( $args['post_status'] ?? '' ) ? array( $posts[207] ) : array_values( $this->posts ) )
		);
		$this->ai->replies[] = FakeAiClient::fixture( 'daily-2026-11-03' );

		$result   = ( new Daily( $this->ai ) )->summarize( '2026-11-03' );
		$markdown = $this->saved[0]['post_content'];

		$this->assertSame( 'inserted', $result['status'], 'the other memory of a pair is citable here, and only here' );
		$this->assertStringContainsString( '- Agents use MCP first (2026-11-01), superseded by: Agents use WP-CLI over SSH first (2026-11-03) (inferred) [[m:201]] [[m:150]]', $markdown );
		$this->assertStringContainsString( '- Builds deploy from a branch (2026-11-03), superseded by: Builds deploy from the build repository (2026-11-05) (inferred) [[m:301]] [[m:207]]', $markdown, 'a memory of the day superseded later is listed with what replaced it' );
		$this->assertStringContainsString( "## Contradictions noticed\n\n- Ship the capture hook on Friday (2026-11-03) conflicts with: Ship on Thursday (2026-11-01); not settled, the later one has weaker provenance (inferred) [[m:203]] [[m:122]]", $markdown );

		$hash                                                  = $this->saved_meta()['input_hash'];
		$this->meta[203][ Model::meta_key( 'contradicts' ) ]   = 0;
		$this->saved                                           = array();
		$this->ai->replies[]                                   = FakeAiClient::fixture( 'daily-2026-11-03' );
		( new Daily( $this->ai ) )->summarize( '2026-11-03' );
		$this->assertNotSame( $hash, $this->saved_meta()['input_hash'], 'a settlement that changes makes the day dirty' );
	}

	public function test_a_hallucinated_or_missing_citation_quarantines_the_daily(): void {
		$reply                                       = FakeAiClient::fixture( 'daily-2026-11-03' );
		$reply['data']['sections']['other'][]        = array(
			'text'  => 'Something nobody recorded.',
			'cites' => array( 999 ),
		);
		$reply['data']['sections']['open_questions'] = array(
			array(
				'text'  => 'Uncited question?',
				'cites' => array(),
			),
		);
		$this->ai->replies[]                         = $reply;

		$result = ( new Daily( $this->ai ) )->summarize( '2026-11-03' );

		$this->assertSame( 'quarantined', $result['status'] );
		$this->assertSame( 'quarantine', $this->saved[0]['post_status'] );
		$this->assertSame( array( 'uncited_bullet:open_questions', 'unknown_citation:999' ), $result['failures'] );
		$this->assertStringContainsString( 'unknown_citation:999', $this->saved_meta()['quarantine_reason'] );
	}

	public function test_secret_like_text_quarantines_the_daily(): void {
		$reply                                    = FakeAiClient::fixture( 'daily-2026-11-03' );
		$reply['data']['sections']['facts'][0]['text'] = 'The key is sk-ant-api03-' . str_repeat( 'Ab3', 10 );
		$this->ai->replies[]                      = $reply;

		$result = ( new Daily( $this->ai ) )->summarize( '2026-11-03' );

		$this->assertSame( 'quarantined', $result['status'] );
		$this->assertStringStartsWith( 'secret_like:', $result['failures'][0] );
	}

	public function test_a_day_over_the_budget_gets_no_daily_and_no_call(): void {
		$result = ( new Daily( $this->ai ) )->summarize( '2026-11-03', 100 );

		$this->assertSame( 'budget_exceeded', $result['status'] );
		$this->assertGreaterThan( 100, $result['tokens'] );
		$this->assertSame( array(), $this->ai->calls );
		$this->assertSame( array(), $this->saved );
	}

	public function test_a_quiet_day_needs_no_daily_and_no_call(): void {
		$this->posts = array();

		$result = ( new Daily( $this->ai ) )->summarize( '2026-11-03' );

		$this->assertSame( 'quiet', $result['status'] );
		$this->assertSame( array(), $this->ai->calls );
	}

	public function test_a_day_whose_inputs_did_not_change_is_not_dreamed_again(): void {
		$this->ai->replies[] = FakeAiClient::fixture( 'daily-2026-11-03' );
		( new Daily( $this->ai ) )->summarize( '2026-11-03' );
		$this->existing                                         = 700;
		$this->meta[700][ Model::meta_key( 'input_hash' ) ] = $this->saved_meta()['input_hash'];

		$again = ( new Daily( $this->ai ) )->summarize( '2026-11-03' );

		$this->assertSame( 'unchanged', $again['status'] );
		$this->assertCount( 1, $this->ai->calls );
	}

	public function test_a_day_whose_inputs_changed_becomes_a_new_revision_of_the_same_post(): void {
		$this->existing                                         = 700;
		$this->meta[700][ Model::meta_key( 'input_hash' ) ] = 'stale';
		$this->ai->replies[]                                    = FakeAiClient::fixture( 'daily-2026-11-03' );

		$result = ( new Daily( $this->ai ) )->summarize( '2026-11-03' );

		$this->assertSame( 'updated', $result['status'] );
		$this->assertSame( 700, $this->saved[0]['ID'] );
	}

	public function test_droppable_sections_are_shed_past_the_cap_and_kept_ones_never(): void {
		$inputs = array();
		foreach ( range( 1, 60 ) as $id ) {
			$inputs[ $id ] = array(
				'kind'      => 'note',
				'origin'    => 'inferred',
				'use_class' => 'fact',
				'quote'     => '',
				'title'     => 'Note ' . $id,
			);
		}
		$long     = str_repeat( 'detail ', 40 );
		$sections = array(
			'decisions' => array_map( static fn ( int $id ): array => array( 'text' => 'Decision ' . $long, 'cites' => array( $id ) ), range( 1, 20 ) ),
			'facts'     => array_map( static fn ( int $id ): array => array( 'text' => 'Fact ' . $long, 'cites' => array( $id ) ), range( 21, 40 ) ),
			'other'     => array_map( static fn ( int $id ): array => array( 'text' => 'Other ' . $long, 'cites' => array( $id ) ), range( 41, 60 ) ),
		);

		$checked = Daily::validate( $sections, $inputs );

		$this->assertCount( 20, $checked['sections']['decisions'], 'decisions are never shed' );
		$this->assertSame( array(), $checked['sections']['other'], '"Everything else" goes first' );
		$this->assertNotEmpty( $checked['sections']['facts'] );
		$this->assertGreaterThan( 0, $checked['report']['shed'] );
		$this->assertSame( array(), $checked['failures'] );
	}
}
