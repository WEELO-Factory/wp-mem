<?php
/**
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem\Tests\Unit;

use Brain\Monkey\Functions;
use DateTimeImmutable;
use DateTimeZone;
use WpMem\Transcript;
use WpMem\Tests\TestCase;

final class TranscriptTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_json_encode' )->alias( static fn ( $value, int $flags = 0 ) => json_encode( $value, $flags ) );
		Functions\when( 'wp_date' )->alias(
			static fn ( string $format, int $timestamp, DateTimeZone $timezone ): string => ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( $timezone )->format( $format )
		);
	}

	/**
	 * @return list<string>
	 */
	public static function fixture( string $name ): array {
		$text = (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/transcripts/' . $name . '.jsonl' );
		return explode( "\n", rtrim( $text, "\n" ) );
	}

	/**
	 * @param list<array{line: int, time: ?int, kind: string, text: string}> $parts
	 * @return list<string>
	 */
	private static function summary( array $parts ): array {
		return array_map( static fn ( array $part ): string => $part['line'] . ' ' . $part['kind'], $parts );
	}

	public function test_claude_code_keeps_typed_text_and_drops_what_the_harness_wrote(): void {
		$parts = Transcript::parts( Transcript::CLAUDE_CODE, self::fixture( 'claude-code' ), 1 );

		$this->assertSame(
			array( '2 human', '3 assistant', '4 tool_use', '5 tool_result', '11 human', '11 pasted', '12 tool_result', '15 human' ),
			self::summary( $parts ),
			'thinking, skill bodies, slash commands, compaction summaries, task notifications, subagent prompts and interruptions are dropped'
		);
		$this->assertSame( "Let's keep the release branch named main, never master.", $parts[0]['text'], 'the system reminder is cut out of the typed text' );
		$this->assertSame( strtotime( '2026-11-03T22:00:00Z' ), $parts[0]['time'] );
		$this->assertSame( "Here is the log:\n\nWhat does it mean?", $parts[4]['text'] );
		$this->assertSame( 'ERROR: disk full on /dev/disk3', $parts[5]['text'] );
		$this->assertSame( 'yes, add the alias', $parts[7]['text'], 'an accepted suggestion is a message the person sent' );
	}

	public function test_tool_use_and_tool_results_are_cut_to_their_budgets(): void {
		$parts = Transcript::parts( Transcript::CLAUDE_CODE, self::fixture( 'claude-code' ), 1 );

		$this->assertSame( 'Bash {"command":"git branch -m main","description":"Rename the branch"}', $parts[2]['text'] );
		$this->assertSame( str_repeat( 'x', Transcript::TOOL_RESULT_CHARS ) . '…', $parts[3]['text'] );
	}

	public function test_codex_keeps_the_person_and_drops_instructions_environment_and_the_reviewer(): void {
		$parts = Transcript::parts( Transcript::CODEX, self::fixture( 'codex' ), 1 );

		$this->assertSame( array( '3 human', '5 tool_use', '6 tool_result', '7 tool_use', '8 tool_result', '9 assistant' ), self::summary( $parts ) );
		$this->assertSame( 'Use the staging site for every test.', $parts[0]['text'] );
		$this->assertSame( 'exec_command {"cmd":"ls"}', $parts[1]['text'] );
		$this->assertSame( "file1\nfile2", $parts[2]['text'] );
		$this->assertSame( 'exec text(1)', $parts[3]['text'] );
		$this->assertSame( 'Script completed', $parts[4]['text'], 'a custom tool output is a JSON list of text items' );
		$this->assertSame( 'Done: staging only.', $parts[5]['text'] );
	}

	public function test_only_typed_text_grounds_a_quote(): void {
		$parts = Transcript::parts( Transcript::CLAUDE_CODE, self::fixture( 'claude-code' ), 1 );

		$this->assertTrue( Transcript::contains_quote( $parts, 'the release branch named main, never master' ) );
		$this->assertTrue( Transcript::contains_quote( $parts, "Let\u{2019}s keep the  release branch\nnamed MAIN" ), 'whitespace, typographic quotes and case are normalized' );
		$this->assertFalse( Transcript::contains_quote( $parts, 'the branch stays main' ), 'assistant text grounds nothing' );
		$this->assertFalse( Transcript::contains_quote( $parts, 'Paolo said never use staging' ), 'a compaction summary grounds nothing (F3)' );
		$this->assertFalse( Transcript::contains_quote( $parts, 'disk full on /dev/disk3' ), 'pasted content grounds nothing (F3)' );
		$this->assertFalse( Transcript::contains_quote( $parts, 'SSH first' ), 'an AskUserQuestion answer is a tool result under the approved rule (F4 open)' );
		$this->assertFalse( Transcript::contains_quote( $parts, 'never' ), 'a quote under eight characters is too weak' );
	}

	public function test_the_filtered_text_labels_every_part_with_its_line(): void {
		$parts = Transcript::parts( Transcript::CLAUDE_CODE, self::fixture( 'claude-code' ), 101 );

		$text = Transcript::render( array_slice( $parts, 0, 4 ), new DateTimeZone( 'Europe/Madrid' ) );

		$this->assertSame(
			implode(
				"\n",
				array(
					"[L102 23:00 user] Let's keep the release branch named main, never master.",
					'[L103 23:00 assistant] Understood: the branch stays main.',
					'[L104 tool_use] Bash {"command":"git branch -m main","description":"Rename the branch"}',
					'[L105 tool_result] ' . str_repeat( 'x', Transcript::TOOL_RESULT_CHARS ) . '…',
				)
			),
			$text
		);
	}

	public function test_lines_that_are_not_json_objects_are_skipped(): void {
		$parts = Transcript::parts( Transcript::CLAUDE_CODE, array( 'not json', '[]', '{"type":"user","message":{"role":"user","content":"Ship it on Friday."},"timestamp":"bad"}' ), 7 );

		$this->assertSame( array( '9 human' ), self::summary( $parts ) );
		$this->assertNull( $parts[0]['time'], 'an unparsable timestamp is no timestamp' );
	}
}
