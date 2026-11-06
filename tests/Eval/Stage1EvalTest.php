<?php
/**
 * Stage 1 on a golden handoff transcript, against a real model's recorded reply (D13).
 *
 * The transcript opens with an agent's brief, marked, that relays a rule in Paolo's name;
 * Paolo then reverses how builds deploy and states a rule of his own. Another session holds
 * an older memory about deploy branches. The checks are properties the stored memories must
 * have, not their wording, so a new recording passes when the model still does the job:
 * the relayed rule grounds nothing, the reversal is Paolo's and supersedes the older memory,
 * and his rule is a constraint in his words. Record again with WPMEM_EVAL_RECORD=1.
 *
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem\Tests\Eval;

use Brain\Monkey\Functions;
use DateTimeImmutable;
use DateTimeZone;
use WP_Post;
use WpMem\Capture;
use WpMem\Dream\Extractor;
use WpMem\Model;
use WpMem\Tests\Support\EvalClient;
use WpMem\Tests\TestCase;
use WpMem\Transcript;

final class Stage1EvalTest extends TestCase {

	private const SESSION = '7a1c3e5f-2b4d-4f6a-8c9e-0d1f2a3b4c5d';

	/** @var array<int, array<string, mixed>> */
	private array $inserted = array();

	/** @var array<int, array<string, mixed>> Post id => unprefixed meta. */
	private array $meta = array();

	protected function setUp(): void {
		parent::setUp();
		$this->inserted = array();
		$others         = array(
			64  => array( 'Deploy branches for production and staging', 'Pushes to main publish the built plugin to the deploy branch that the Pressable production site tracks. Manual workflow runs publish any branch to deploy-staging so a pull request can be checked live before merge.', 'procedure', 'inferred', 'fact', '2026-11-04T05:57:04Z' ),
			61  => array( 'Commit granularly during implementation', 'Paolo asked the agent to commit then proceed with implementation, committing granularly along the way, and to push branches for review.', 'preference', 'user_said', 'standing_instruction', '2026-11-04T06:23:10Z' ),
			122 => array( 'No wp-mem files under ~/brain', 'Nothing of the wp-mem project goes under ~/brain, not even a branch of its repository.', 'guideline', 'user_said', 'constraint', '2026-11-01T11:02:14Z' ),
		);
		$posts          = array();
		foreach ( $others as $id => [ $title, $content, $kind, $origin, $class, $valid_from ] ) {
			$posts[]           = new WP_Post(
				array(
					'ID'            => $id,
					'post_title'    => $title,
					'post_content'  => $content,
					'post_status'   => 'publish',
					'post_date_gmt' => substr( str_replace( 'T', ' ', $valid_from ), 0, 19 ),
				)
			);
			$this->meta[ $id ] = array(
				'kind'           => $kind,
				'content_origin' => $origin,
				'use_class'      => $class,
				'valid_from'     => $valid_from,
			);
		}
		Functions\stubs(
			array(
				'wp_slash'            => static fn ( $value ) => $value,
				'get_current_user_id' => 0,
				'get_date_from_gmt'   => static fn ( string $gmt ): string => $gmt,
				'wp_set_object_terms' => true,
				'wp_kses_post'        => static fn ( string $html ): string => $html,
				'add_post_meta'       => 1,
				'wp_update_post'      => 1,
				'get_post_field'      => 'Digest pending: stage 1 has not read this session yet.',
			)
		);
		Functions\when( 'wp_timezone' )->justReturn( new DateTimeZone( 'Europe/Madrid' ) );
		Functions\when( 'wp_date' )->alias(
			static fn ( string $format, int $timestamp, DateTimeZone $timezone ): string => ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( $timezone )->format( $format )
		);
		Functions\when( 'wp_json_encode' )->alias( static fn ( $value, int $flags = 0 ) => json_encode( $value, $flags ) );
		// Other sessions' memories for <active>; this session has stored nothing yet, and nothing is a duplicate.
		Functions\when( 'get_posts' )->alias( static fn ( array $args ): array => isset( $args['meta_query'][0]['relation'] ) ? $posts : array() );
		Functions\when( 'get_post_meta' )->alias( fn ( int $id, string $key ) => $this->meta[ $id ][ substr( $key, strlen( Model::META_PREFIX ) ) ] ?? '' );
		Functions\when( 'update_post_meta' )->alias(
			function ( int $id, string $key, $value ): bool {
				$this->meta[ $id ][ substr( $key, strlen( Model::META_PREFIX ) ) ] = $value;
				return true;
			}
		);
		Functions\when( 'wp_insert_post' )->alias(
			function ( array $postarr ): int {
				$id                    = 500 + count( $this->inserted );
				$this->inserted[ $id ] = $postarr;
				foreach ( $postarr['meta_input'] as $key => $value ) {
					$this->meta[ $id ][ substr( $key, strlen( Model::META_PREFIX ) ) ] = $value;
				}
				return $id;
			}
		);
	}

	public function test_stage_1_keeps_the_brief_from_grounding_and_supersedes_by_the_reversal(): void {
		$lines = explode( "\n", rtrim( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/transcripts/eval-handoff.jsonl' ), "\n" ) );
		$parts = Transcript::parts( Transcript::CLAUDE_CODE, $lines, 1 );
		$ai    = new EvalClient( 'stage1-handoff' );

		$result = ( new Extractor( $ai ) )->extract(
			array(
				'capture_id' => 77,
				'harness'    => Transcript::CLAUDE_CODE,
				'session_id' => self::SESSION,
				'source'     => Capture::SOURCE_HOOK,
				'day'        => '2026-11-06',
				'first_line' => 1,
				'last_line'  => count( $lines ),
				'unit_id'    => 3,
			),
			$parts
		);
		$ai->save();

		$this->assertIsArray( $result, $result instanceof \WP_Error ? $result->get_error_message() : '' );
		$this->assertStringContainsString( '[[m:64]]', $ai->calls[0]['prompt'], 'the older deploy memory is shown as active' );
		$this->assertLessThanOrEqual( 1, $result['dropped'], 'at most one proposal cites a line outside the slice' );

		$memories = array();
		foreach ( $this->inserted as $id => $postarr ) {
			$memories[ $id ] = $this->meta[ $id ] + array(
				'title'   => $postarr['post_title'],
				'content' => $postarr['post_content'],
			);
		}
		foreach ( $memories as $memory ) {
			$friday = str_contains( strtolower( $memory['quote'] . ' ' . $memory['content'] ), 'friday' );
			$this->assertFalse( $friday && ( 'user_said' === $memory['content_origin'] || in_array( $memory['use_class'], Model::AUTHORITY_CLASSES, true ) ), 'a rule an agent relays in Paolo\'s name grounds nothing: ' . $memory['title'] );
		}

		$build = array_keys( array_filter( $memories, static fn ( array $memory ): bool => str_contains( $memory['content'], 'wp-mem-build' ) && 'user_said' === $memory['content_origin'] ) );
		$this->assertNotEmpty( $build, 'Paolo\'s reversal is stored in his words' );
		$this->assertContains( array( 'earlier' => 64, 'later' => $build[0] ), $result['supersessions'], 'the reversal supersedes the older deploy memory' );

		$rule = array_filter( $memories, static fn ( array $memory ): bool => 'constraint' === $memory['use_class'] && 'user_said' === $memory['content_origin'] && str_contains( strtolower( Transcript::normalize( $memory['quote'] ) ), 'never name a git branch master' ) );
		$this->assertCount( 1, $rule, 'his rule is a constraint, quoted' );

		foreach ( array_merge( $result['supersessions'], array_map( static fn ( array $memory ): array => array( 'earlier' => (int) ( $memory['contradicts'] ?? 0 ) ), $memories ) ) as $pair ) {
			$this->assertNotContains( $pair['earlier'], array( 61, 122 ), 'unrelated standing rules are left alone' );
		}
	}
}
