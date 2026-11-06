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

	/** @var array<int, string> Post id => status, publish when unset. */
	private array $statuses = array();

	/** @var array<int, string> Post id => post_content, for the stored daily. */
	private array $content = array();

	/** @var list<array<string, mixed>> */
	private array $revisions = array();

	protected function setUp(): void {
		parent::setUp();
		$this->ai       = new FakeAiClient();
		$this->saved    = array();
		$this->terms    = array();
		$this->added    = array();
		$this->existing  = null;
		$this->statuses  = array();
		$this->content   = array();
		$this->revisions = array();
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
		Functions\when( 'get_post_status' )->alias( fn ( int $id ): string => $this->statuses[ $id ] ?? 'publish' );
		Functions\when( 'get_post_field' )->alias( fn ( string $field, int $id ): string => 'post_content' === $field ? (string) ( $this->content[ $id ] ?? '' ) : '' );
		Functions\when( 'update_post_meta' )->alias(
			function ( int $id, string $key, $value ): bool {
				$this->meta[ $id ][ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'update_metadata' )->alias(
			function ( string $type, int $id, string $key, $value ): bool {
				$this->meta[ $id ][ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'get_post' )->alias( fn ( int $id ) => isset( $this->content[ $id ] ) ? array( 'ID' => $id, 'post_content' => $this->content[ $id ], 'post_type' => Model::POST_TYPE ) : null );
		Functions\when( '_wp_put_post_revision' )->alias(
			function ( array $post ): int {
				$this->revisions[] = $post;
				return 900 + count( $this->revisions );
			}
		);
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
		$this->ai->replies[] = FakeAiClient::fixture( 'judge-2026-11-03' );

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
		$this->ai->replies[] = FakeAiClient::fixture( 'judge-2026-11-03' );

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
		$this->ai->replies[]                                   = FakeAiClient::fixture( 'judge-2026-11-03' );
		( new Daily( $this->ai ) )->summarize( '2026-11-03' );
		$this->assertNotSame( $hash, $this->saved_meta()['input_hash'], 'a settlement that changes makes the day dirty' );
	}

	/**
	 * A judge reply: the bullets it finds unsupported, by number; every other one supported.
	 *
	 * @param list<int> $unsupported
	 * @return array<string, mixed>
	 */
	private static function judge_reply( int $count, array $unsupported = array() ): array {
		$reply                     = FakeAiClient::fixture( 'judge-2026-11-03' );
		$reply['data']['verdicts'] = array_map(
			static fn ( int $n ): array => array(
				'bullet'    => $n,
				'reason'    => in_array( $n, $unsupported, true ) ? 'No cited memory says MCP is the fallback.' : 'Stated.',
				'supported' => ! in_array( $n, $unsupported, true ),
			),
			range( 1, $count )
		);
		return $reply;
	}

	public function test_the_judge_reads_five_bullets_human_and_constraint_claims_first(): void {
		$this->ai->replies[] = FakeAiClient::fixture( 'daily-2026-11-03' );
		$this->ai->replies[] = self::judge_reply( 5 );

		( new Daily( $this->ai ) )->summarize( '2026-11-03' );

		$judge = $this->ai->calls[1];
		$this->assertSame( 'cheap', $judge['tier'] );
		$this->assertSame( 5, substr_count( $judge['prompt'], '<bullet n=' ) );
		$this->assertLessThan( strpos( $judge['prompt'], "jupiter's disk" ), strpos( $judge['prompt'], 'Agents use WP-CLI over SSH first' ), 'a user_said bullet is read before a tool_output one' );
		$this->assertStringContainsString( "The person's words: \"never name a branch master\"", $judge['prompt'] );
		$this->assertStringNotContainsString( 'Ship the capture hook on Friday (inferred, fact)', $judge['prompt'], 'a bullet the validator added restates a memory and is not sampled' );
		$report = json_decode( $this->saved_meta()['validation'], true )['judge'];
		$this->assertSame( 5, $report['sampled'] );
		$this->assertSame( 4100, $this->saved_meta()['tokens_in'], 'the judge\'s tokens count with the daily\'s' );
	}

	public function test_a_bullet_the_judge_finds_unsupported_quarantines_a_new_daily_and_is_named(): void {
		$this->ai->replies[] = FakeAiClient::fixture( 'daily-2026-11-03' );
		$this->ai->replies[] = self::judge_reply( 5, array( 1 ) );

		$result = ( new Daily( $this->ai ) )->summarize( '2026-11-03' );

		$this->assertSame( 'quarantined', $result['status'] );
		$this->assertStringStartsWith( 'judge:decisions#1 "Agents use WP-CLI over SSH first and MCP as the fallback."', $result['failures'][0] );
		$this->assertStringContainsString( 'No cited memory says MCP is the fallback', $this->saved_meta()['quarantine_reason'] );
	}

	public function test_a_bullet_the_judge_leaves_unanswered_is_not_validated(): void {
		$this->ai->replies[] = FakeAiClient::fixture( 'daily-2026-11-03' );
		$this->ai->replies[] = self::judge_reply( 4 );

		$result = ( new Daily( $this->ai ) )->summarize( '2026-11-03' );

		$this->assertSame( 'quarantined', $result['status'] );
		$this->assertSame( array( 'judge_missing:facts#1' ), $result['failures'] );
	}

	public function test_a_re_dream_that_would_drop_a_quarter_of_the_cited_ids_is_rejected_and_the_valid_daily_stays(): void {
		$this->existing                                     = 700;
		$this->meta[700][ Model::meta_key( 'input_hash' ) ] = 'stale';
		$this->content[700]                                 = '- One. [[m:201]] [[m:211]] [[m:212]] [[m:213]] [[m:214]] [[m:215]]';
		$this->statuses[215]                                = 'superseded';
		$this->ai->replies[]                                = FakeAiClient::fixture( 'daily-2026-11-03' );
		$this->ai->replies[]                                = self::judge_reply( 5 );

		$result = ( new Daily( $this->ai ) )->summarize( '2026-11-03' );

		$this->assertSame( 'rejected', $result['status'] );
		$this->assertSame( 700, $result['id'] );
		$this->assertSame( array(), $this->saved, 'the valid revision stays the content' );
		$this->assertStringStartsWith( 'redream_loss: 4 of the 6 ids', $result['failures'][0], 'a memory that left on purpose is no loss' );
		$this->assertStringStartsWith( '# Daily summary: 2026-11-03', $this->revisions[0]['post_content'], 'the rejected output is kept as a revision' );
		$this->assertSame( 700, $this->revisions[0]['ID'] );
		$rejected = json_decode( $this->meta[700][ Model::meta_key( 'redream_rejected' ) ], true );
		$this->assertSame( 901, $rejected['revision'] );
		$this->assertStringStartsWith( 'redream_loss', $this->meta[901][ Model::meta_key( 'redream_rejected' ) ] );
	}

	public function test_bullets_the_validator_shed_for_size_are_no_loss(): void {
		$sections = array( 'facts' => array( array( 'text' => 'Kept.', 'cites' => array( 211 ) ) ) );
		$this->content[700] = '- One. [[m:211]] [[m:212]] [[m:213]]';

		$this->assertNotNull( Daily::loss( 700, $sections ) );
		$this->assertNull( Daily::loss( 700, $sections, array( 212, 213 ) ), 'a busy day sheds what does not fit; the guard looks for a broken re-dream' );
	}

	public function test_the_judge_writes_its_reason_before_its_verdict(): void {
		$this->assertSame( array( 'bullet', 'reason', 'supported' ), array_keys( Daily::judge_schema()['properties']['verdicts']['items']['properties'] ) );
	}

	public function test_the_owner_can_accept_a_re_dream_the_guard_would_reject(): void {
		$this->existing                                     = 700;
		$this->meta[700][ Model::meta_key( 'input_hash' ) ] = 'stale';
		$this->content[700]                                 = '- One. [[m:211]] [[m:212]] [[m:213]]';
		$this->ai->replies[]                                = FakeAiClient::fixture( 'daily-2026-11-03' );
		$this->ai->replies[]                                = self::judge_reply( 5 );

		$result = ( new Daily( $this->ai ) )->summarize( '2026-11-03', PHP_INT_MAX, true );

		$this->assertSame( 'updated', $result['status'] );
		$this->assertSame( 700, $this->saved[0]['ID'] );
	}

	public function test_a_re_dream_the_judge_fails_is_rejected_not_quarantined(): void {
		$this->existing                                     = 700;
		$this->meta[700][ Model::meta_key( 'input_hash' ) ] = 'stale';
		$this->content[700]                                 = '- Old. [[m:201]] [[m:202]] [[m:204]]';
		$this->ai->replies[]                                = FakeAiClient::fixture( 'daily-2026-11-03' );
		$this->ai->replies[]                                = self::judge_reply( 5, array( 2 ) );

		$result = ( new Daily( $this->ai ) )->summarize( '2026-11-03' );

		$this->assertSame( 'rejected', $result['status'], 'quarantine is only for a day with no valid revision' );
		$this->assertSame( array(), $this->saved );
	}

	public function test_a_quarantined_daily_is_summarized_again_even_with_the_same_inputs(): void {
		$this->ai->replies[] = FakeAiClient::fixture( 'daily-2026-11-03' );
		$this->ai->replies[] = self::judge_reply( 5, array( 1 ) );
		( new Daily( $this->ai ) )->summarize( '2026-11-03' );
		$this->existing                                     = 700;
		$this->statuses[700]                                = 'quarantine';
		$this->meta[700][ Model::meta_key( 'input_hash' ) ] = $this->saved_meta()['input_hash'];
		$this->ai->replies[]                                = FakeAiClient::fixture( 'daily-2026-11-03' );
		$this->ai->replies[]                                = self::judge_reply( 5 );

		$retry = ( new Daily( $this->ai ) )->summarize( '2026-11-03' );

		$this->assertSame( 'updated', $retry['status'], 'a retry is a new revision of the same post' );
	}

	public function test_a_human_rule_no_bullet_carried_with_its_class_comes_back_verbatim(): void {
		$reply                                      = FakeAiClient::fixture( 'daily-2026-11-03' );
		$reply['data']['sections']['preferences'][0] = array(
			'text'  => 'Branches are called main, not master.',
			'cites' => array( 202 ),
		);
		$this->ai->replies[]                         = $reply;
		$this->ai->replies[]                         = FakeAiClient::fixture( 'judge-2026-11-03' );

		( new Daily( $this->ai ) )->summarize( '2026-11-03' );
		$markdown = $this->saved[0]['post_content'];

		$this->assertStringContainsString( '- Branches are called main, not master. (user_said) [[m:202]]', $markdown, 'a paraphrase is lowered to a fact' );
		$this->assertStringContainsString( '- Never name a branch master: "never name a branch master" (user_said, constraint) [[m:202]]', $markdown, 'and the rule comes back in the person\'s words' );
		$this->assertStringContainsString( 'Quote: "never name a branch master"', $this->ai->calls[0]['prompt'], 'the model is shown the words to copy' );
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
		$this->ai->replies[] = FakeAiClient::fixture( 'judge-2026-11-03' );
		( new Daily( $this->ai ) )->summarize( '2026-11-03' );
		$this->existing                                         = 700;
		$this->meta[700][ Model::meta_key( 'input_hash' ) ] = $this->saved_meta()['input_hash'];

		$again = ( new Daily( $this->ai ) )->summarize( '2026-11-03' );

		$this->assertSame( 'unchanged', $again['status'] );
		$this->assertCount( 2, $this->ai->calls, 'the daily and its judge, once' );
	}

	public function test_a_day_whose_inputs_changed_becomes_a_new_revision_of_the_same_post(): void {
		$this->existing                                         = 700;
		$this->meta[700][ Model::meta_key( 'input_hash' ) ] = 'stale';
		$this->content[700]                                     = '- Old bullet. [[m:201]] [[m:202]] [[m:203]] [[m:204]]';
		$this->ai->replies[]                                    = FakeAiClient::fixture( 'daily-2026-11-03' );
		$this->ai->replies[]                                    = FakeAiClient::fixture( 'judge-2026-11-03' );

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
