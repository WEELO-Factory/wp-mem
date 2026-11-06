<?php
/**
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem\Tests\Unit;

use Brain\Monkey\Functions;
use DateTimeImmutable;
use DateTimeZone;
use WP_Post;
use WpMem\ContextPack;
use WpMem\Model;
use WpMem\Tests\TestCase;

final class ContextPackTest extends TestCase {

	/** @var array<string, list<WP_Post>> Query kind => posts. */
	private array $results = array();

	/** @var array<int, array<string, string>> */
	private array $meta = array();

	/** @var list<array<string, mixed>> */
	private array $queries = array();

	private int $now;

	protected function setUp(): void {
		parent::setUp();
		$this->results = array(
			'standing' => array(),
			'dailies'  => array(),
			'tail'     => array(),
		);
		$this->meta    = array();
		$this->queries = array();
		$this->now     = ( new DateTimeImmutable( '2026-11-04 12:00:00', new DateTimeZone( 'Europe/Madrid' ) ) )->getTimestamp();

		Functions\when( 'wp_timezone' )->justReturn( new DateTimeZone( 'Europe/Madrid' ) );
		Functions\when( 'get_post_meta' )->alias( fn ( int $id, string $key ) => $this->meta[ $id ][ $key ] ?? '' );
		Functions\when( 'get_the_title' )->alias( static fn ( int $id ): string => 'Memory ' . $id );
		Functions\when( 'get_posts' )->alias(
			function ( array $args ): array {
				if ( isset( $args['post__in'] ) ) {
					return array_values( array_intersect( $this->results['superseded'] ?? array(), $args['post__in'] ) );
				}
				$this->queries[] = $args;
				if ( isset( $args['date_query'] ) ) {
					return $this->results['tail'];
				}
				if ( isset( $args['meta_key'] ) ) {
					return $this->results['dailies'];
				}
				return $this->results['standing'];
			}
		);
	}

	private function post( string $where, int $id, string $kind, string $title, string $body, string $date, string $origin = 'user_said', string $use_class = 'fact', string $period = '' ): void {
		$this->results[ $where ][] = new WP_Post(
			array(
				'ID'           => $id,
				'post_type'    => Model::POST_TYPE,
				'post_title'   => $title,
				'post_content' => $body,
				'post_date'    => $date,
			)
		);
		$this->meta[ $id ]         = array(
			Model::meta_key( 'kind' )           => $kind,
			Model::meta_key( 'content_origin' ) => $origin,
			Model::meta_key( 'use_class' )      => $use_class,
			Model::meta_key( 'period' )         => $period,
		);
	}

	private function fill(): void {
		$this->post( 'standing', 11, 'guideline', 'Never name a branch master', 'Never name a git branch master; use main.', '2026-09-01 10:00:00', 'user_said', 'constraint' );
		$this->post( 'standing', 12, 'commitment', 'Ship the capture hook on Friday', 'Ship the capture hook on Friday.', '2026-11-02 18:00:00', 'inferred' );
		$this->post( 'dailies', 703, 'summary', 'Daily summary: 2026-11-03', "# Daily summary: 2026-11-03\n\n## Decisions\n\n- Agents use SSH first. (user_said) [[m:31]]", '2026-11-03 23:59:59', 'inferred', 'fact', '2026-11-03' );
		$this->post( 'dailies', 702, 'summary', 'Daily summary: 2026-11-02', "# Daily summary: 2026-11-02\n\n## Decisions\n\nnone", '2026-11-02 23:59:59', 'inferred', 'fact', '2026-11-02' );
		$this->post( 'tail', 41, 'decision', 'Use the staging site for tests', 'Use the staging site for every test.', '2026-11-04 09:30:00' );
		$this->post( 'tail', 40, 'fact', 'jupiter has 40 GB free', 'jupiter has 40 GB free after the cleanup.', '2026-11-04 08:00:00', 'tool_output', 'observation' );
	}

	/**
	 * @param array<string, mixed> $context
	 * @return array<string, mixed>
	 */
	private function build( int $budget = ContextPack::DEFAULT_BUDGET, array $context = array() ): array {
		return ContextPack::build( $budget, $context + array( 'now' => $this->now ) );
	}

	public function test_the_pack_reads_standing_then_days_then_the_tail_then_the_index(): void {
		$this->fill();

		$pack     = $this->build( ContextPack::DEFAULT_BUDGET, array( 'user' => 'claude-sol', 'session' => 'sol/1eed010a' ) );
		$markdown = $pack['markdown'];

		$this->assertStringStartsWith( "# wp-mem context pack\n\nSpace shared · 2026-11-04 12:00 Europe/Madrid · for claude-sol (sol/1eed010a) · wp-mem ", $markdown );
		$this->assertStringContainsString( "Overdue: no\nIncomplete: no\n", $markdown );
		$order = array_map( static fn ( string $heading ): int => (int) strpos( $markdown, $heading ), array( '## Standing', '## Recent days', '## Since the last daily', '## Index' ) );
		$this->assertSame( $order, array_values( array_unique( $order ) ) );
		$sorted = $order;
		sort( $sorted );
		$this->assertSame( $sorted, $order );

		$this->assertStringContainsString( "- **Never name a branch master** (guideline, user_said, constraint, 2026-09-01) [[m:11]]\n  Never name a git branch master; use main.", $markdown, 'standing items whatever their age (D15)' );
		$this->assertStringContainsString( '- **Ship the capture hook on Friday** (commitment, inferred, 2026-11-02) [[m:12]]', $markdown );
		$this->assertLessThan( strpos( $markdown, '### Daily summary: 2026-11-03' ), strpos( $markdown, '### Daily summary: 2026-11-02' ), 'dailies read oldest to newest' );
		$this->assertStringContainsString( "#### Decisions\n", $markdown, 'daily headings sit under the pack' );
		$this->assertStringContainsString( 'Daily id: [[m:703]]', $markdown );
		$this->assertLessThan( strpos( $markdown, '[[m:40]]' ), strpos( $markdown, '[[m:41]]' ), 'the tail is newest first' );
		$this->assertStringContainsString( '- **Use the staging site for tests** (decision, user_said, 09:30) [[m:41]]', $markdown );
		$this->assertStringContainsString( '- [[m:31]] Memory 31', $markdown, 'ids cited inside a daily are indexed' );
		$this->assertSame( array( 11, 12, 31, 41, 40 ), $pack['ids'] );
		$this->assertFalse( $pack['incomplete'] );

		$tail_query = $this->queries[2];
		$this->assertSame( '2026-11-03 23:59:59', $tail_query['date_query'][0]['after'], 'the tail starts after the last closed day' );
		$this->assertSame( '2026-11-04', $this->queries[1]['meta_query'][1]['value'], 'only closed days' );
	}

	public function test_a_daily_citing_a_memory_superseded_since_marks_it_with_its_replacement(): void {
		$this->fill();
		$this->results['superseded'] = array( 31 );
		$this->meta[31]              = array( Model::meta_key( 'superseded_by' ) => '87' );

		$markdown = $this->build()['markdown'];

		$this->assertStringContainsString( '- Agents use SSH first. (user_said) [[m:31]] (superseded by [[m:87]])', $markdown, 'an agent reading an older daily never follows a superseded decision' );
		$this->assertStringContainsString( 'A superseded memory appears only where a daily cites it', $markdown );
	}

	public function test_a_daily_whose_re_dream_was_rejected_is_carried_with_a_header_note(): void {
		$this->fill();
		$this->meta[703][ Model::meta_key( 'redream_rejected' ) ] = '{"reason":"redream_loss"}';

		$markdown = $this->build()['markdown'];

		$this->assertStringContainsString( 'Re-dream rejected for 2026-11-03: each daily shown is the last valid one', $markdown );
		$this->assertStringContainsString( '### Daily summary: 2026-11-03', $markdown, 'the day still counts as covered' );
	}

	public function test_a_standing_item_written_since_the_last_daily_is_not_listed_twice(): void {
		$this->fill();
		$this->results['tail'][] = $this->results['standing'][0];

		$pack = $this->build();

		$this->assertSame( 1, substr_count( $pack['markdown'], '- **Never name a branch master**' ) );
	}

	public function test_a_small_budget_drops_the_dailies_and_lists_them(): void {
		$this->fill();

		$pack = $this->build( ContextPack::MIN_BUDGET );

		$this->assertStringContainsString( "## Recent days\n\nnone", $pack['markdown'] );
		$this->assertStringContainsString( 'Not included for size: [[m:703]] Memory 703 · [[m:702]] Memory 702', $pack['markdown'], 'omitted ids carry their titles' );
		$this->assertStringContainsString( '[[m:11]]', $pack['markdown'], 'standing items stay' );
		$this->assertFalse( $pack['incomplete'], 'dailies are not never-dropped content' );
	}

	public function test_standing_items_that_do_not_fit_mark_the_pack_incomplete(): void {
		foreach ( range( 1, 60 ) as $id ) {
			$this->post( 'standing', $id, 'guideline', 'Rule ' . $id, str_repeat( 'A long standing rule. ', 20 ), '2026-10-01 10:00:00', 'user_said', 'constraint' );
		}

		$pack = $this->build( ContextPack::MIN_BUDGET );

		$this->assertTrue( $pack['incomplete'] );
		$this->assertStringContainsString( 'Incomplete: yes', $pack['markdown'] );
		$this->assertNotEmpty( $pack['omitted'] );
		$this->assertStringContainsString( '[[m:' . $pack['omitted'][0] . ']]', explode( '## Standing', $pack['markdown'] )[0], 'omitted ids are listed in the header for get (O7)' );
	}

	public function test_a_busy_day_uses_the_budget_the_dailies_leave(): void {
		foreach ( range( 1, 30 ) as $n ) {
			$this->post( 'tail', 100 + $n, 'decision', 'Decision ' . $n, str_repeat( 'A decision made today. ', 10 ), '2026-11-04 09:00:00' );
		}

		$pack = $this->build();

		$this->assertSame( array(), $pack['omitted'], 'thirty decisions fit an 8,000-token pack' );
		$this->assertFalse( $pack['incomplete'] );
		$this->assertStringContainsString( '[[m:130]]', $pack['markdown'] );
	}

	public function test_an_overdue_dreamer_is_named_in_the_header(): void {
		$pack = $this->build( ContextPack::DEFAULT_BUDGET, array( 'overdue' => array( 'no daily for 2026-11-03 yet' ) ) );

		$this->assertStringContainsString( 'Overdue: yes, no daily for 2026-11-03 yet. Recent work may be missing from this pack.', $pack['markdown'] );
	}

	public function test_without_a_daily_the_tail_covers_the_last_two_days(): void {
		$this->post( 'tail', 41, 'decision', 'Use the staging site for tests', 'Use the staging site for every test.', '2026-11-04 09:30:00' );

		$pack = $this->build();

		$this->assertSame( '2026-11-02 12:00:00', $this->queries[2]['date_query'][0]['after'] );
		$this->assertStringContainsString( "## Standing\n\nConstraints, standing instructions and commitments, whatever their age.\n\nnone", $pack['markdown'] );
		$this->assertStringContainsString( '[[m:41]]', $pack['markdown'] );
	}

	public function test_an_agent_that_has_not_read_the_skill_is_offered_it(): void {
		$pack = $this->build( ContextPack::DEFAULT_BUDGET, array( 'offer' => true ) );

		$this->assertStringContainsString( 'read the memory/skill resource', $pack['markdown'] );
	}
}
