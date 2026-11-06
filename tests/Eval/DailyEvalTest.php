<?php
/**
 * The daily and its judge on a golden day, against a real model's recorded replies (D13).
 *
 * The day holds what stage 1 should make of the golden handoff: Paolo's reversal, which
 * superseded an older memory, his rule, a tool observation, and the agent's own plan. The
 * checks: the daily validates, the judge supports every bullet it reads, the rule keeps its
 * words and its constraint label, the agent's plan is never presented as Paolo's, and the
 * supersession is listed with both memories cited. Record again with WPMEM_EVAL_RECORD=1.
 *
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem\Tests\Eval;

use Brain\Monkey\Functions;
use DateTimeZone;
use WP_Post;
use WpMem\Dream\Daily;
use WpMem\Model;
use WpMem\Tests\Support\EvalClient;
use WpMem\Tests\TestCase;

final class DailyEvalTest extends TestCase {

	/** @var list<array<string, mixed>> */
	private array $saved = array();

	public function test_the_daily_validates_keeps_the_rule_verbatim_and_lists_the_supersession(): void {
		$day   = array(
			501 => array( 'decision', 'user_said', 'fact', 'Builds publish to p3ob7o/wp-mem-build', 'Paolo decided that builds no longer go to a deploy branch of the source repository: from now on they publish to the separate repository p3ob7o/wp-mem-build, which Pressable tracks.', 'From now on, publish them to the separate repository p3ob7o/wp-mem-build', '2026-11-06 11:03:00', 64 ),
			502 => array( 'guideline', 'user_said', 'constraint', 'Never name a git branch master', 'In every repository, git branches are named main, never master.', 'never name a git branch master, always main', '2026-11-06 11:06:00', 0 ),
			503 => array( 'fact', 'tool_output', 'observation', 'The workflow change is pushed', 'git push of spike/pr2-first-handoff to github.com:p3ob7o/wp-mem moved it from 2090aa2 to 5c1d9e0.', '', '2026-11-06 11:05:04', 0 ),
			504 => array( 'fact', 'inferred', 'fact', 'The workflow will push builds with a deploy key', 'The agent plans to change the deploy workflow so it pushes the built plugin to p3ob7o/wp-mem-build with a deploy key and stops publishing the deploy branch.', '', '2026-11-06 11:03:30', 0 ),
		);
		$posts = array();
		$meta  = array();
		foreach ( $day as $id => [ $kind, $origin, $class, $title, $content, $quote, $date, $supersedes ] ) {
			$posts[ $id ] = new WP_Post(
				array(
					'ID'           => $id,
					'post_type'    => Model::POST_TYPE,
					'post_title'   => $title,
					'post_content' => $content,
					'post_date'    => $date,
					'post_status'  => 'publish',
				)
			);
			$meta[ $id ]  = array(
				'kind'           => $kind,
				'content_origin' => $origin,
				'use_class'      => $class,
				'quote'          => $quote,
				'supersedes'     => $supersedes,
			);
		}
		$old      = new WP_Post(
			array(
				'ID'           => 64,
				'post_type'    => Model::POST_TYPE,
				'post_title'   => 'Deploy branches for production and staging',
				'post_content' => 'Pushes to main publish the built plugin to the deploy branch that the Pressable production site tracks.',
				'post_date'    => '2026-11-04 06:57:04',
				'post_status'  => 'superseded',
			)
		);
		$meta[64] = array(
			'kind'           => 'procedure',
			'content_origin' => 'inferred',
			'use_class'      => 'fact',
			'superseded_by'  => 501,
		);
		Functions\stubs(
			array(
				'wp_slash'            => static fn ( $value ) => $value,
				'delete_post_meta'    => true,
				'add_post_meta'       => 1,
				'wp_set_object_terms' => array(),
			)
		);
		Functions\when( 'wp_timezone' )->justReturn( new DateTimeZone( 'Europe/Madrid' ) );
		Functions\when( 'wp_json_encode' )->alias( static fn ( $value ) => json_encode( $value ) );
		Functions\when( 'get_posts' )->alias( static fn ( array $args ): array => 'ids' === ( $args['fields'] ?? '' ) || 'superseded' === ( $args['post_status'] ?? '' ) ? array() : array_values( $posts ) );
		Functions\when( 'get_post' )->alias( static fn ( int $id ) => 64 === $id ? $old : ( $posts[ $id ] ?? null ) );
		Functions\when( 'get_post_meta' )->alias( static fn ( int $id, string $key ) => $meta[ $id ][ substr( $key, strlen( Model::META_PREFIX ) ) ] ?? '' );
		Functions\when( 'wp_insert_post' )->alias(
			function ( array $postarr ): int {
				$this->saved[] = $postarr;
				return 700;
			}
		);
		$ai = new EvalClient( 'daily-handoff' );

		$result = ( new Daily( $ai ) )->summarize( '2026-11-06' );
		$ai->save();

		$this->assertIsArray( $result, $result instanceof \WP_Error ? $result->get_error_message() : '' );
		$this->assertSame( array(), $result['failures'], 'the validator and the judge pass' );
		$this->assertSame( 'inserted', $result['status'] );
		$this->assertSame( array( 'mid', 'cheap' ), array_column( $ai->calls, 'tier' ), 'the daily on the mid tier, its judge on the cheap one' );
		$markdown   = (string) $this->saved[0]['post_content'];
		$validation = json_decode( (string) $this->saved[0]['meta_input'][ Model::meta_key( 'validation' ) ], true );
		$this->assertGreaterThan( 0, $validation['judge']['sampled'] );
		$this->assertSame( array( true ), array_values( array_unique( array_column( $validation['judge']['verdicts'], 'supported' ) ) ) );
		$this->assertMatchesRegularExpression( '/never name a git branch master, always main.*\(user_said, constraint\) .*\[\[m:502\]\]/i', $markdown, 'the rule keeps its words and its label' );
		$this->assertSame( 0, $validation['authority_lowered'], 'no bullet claimed an authority its memories lack' );
		$this->assertStringContainsString( 'Deploy branches for production and staging (2026-11-04), superseded by: Builds publish to p3ob7o/wp-mem-build (2026-11-06)', $markdown );
		foreach ( preg_split( '/\n/', $markdown ) ?: array() as $line ) {
			if ( str_contains( $line, '[[m:504]]' ) ) {
				$this->assertStringNotContainsString( '(user_said', $line, 'the agent\'s plan is never presented as Paolo\'s' );
			}
		}
	}
}
