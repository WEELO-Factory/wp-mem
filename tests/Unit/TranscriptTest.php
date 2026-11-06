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

	/**
	 * A user-role line as an app other than the CLI records it: T3 Code writes
	 * an agent's brief and a typed message with the same fields.
	 *
	 * @param array<string, mixed> $fields
	 */
	private static function user_line( string $text, array $fields = array() ): string {
		return (string) json_encode(
			$fields + array(
				'type'         => 'user',
				'promptSource' => 'sdk',
				'turnOrigin'   => 'sdk',
				'entrypoint'   => 't3-code',
				'timestamp'    => '2026-11-06T16:23:56.000Z',
				'message'      => array(
					'role'    => 'user',
					'content' => $text,
				),
			)
		);
	}

	public function test_a_prompt_that_starts_with_the_agent_marker_is_agent_text_and_grounds_nothing(): void {
		$brief = "[agent brief from the earlier PR3 thread, not Paolo's own words]\n\nPaolo said: never deploy on a Friday.";
		$parts = Transcript::parts( Transcript::CLAUDE_CODE, array( self::user_line( $brief ), self::user_line( 'Never deploy on a Friday, please.' ) ), 5 );

		$this->assertSame( array( '5 agent', '6 human' ), self::summary( $parts ), 'T3 records both alike; only the marker tells them apart' );
		$this->assertSame( $brief, $parts[0]['text'] );
		$this->assertFalse( Transcript::contains_quote( array( $parts[0] ), 'never deploy on a Friday' ), 'words an agent relays are not the person\'s' );
		$this->assertTrue( Transcript::contains_quote( $parts, 'Never deploy on a Friday' ), 'the typed message still grounds' );
		$this->assertStringContainsString( '[L5 17:23 agent] [agent brief', Transcript::render( $parts, new DateTimeZone( 'Europe/Madrid' ) ) );
	}

	public function test_the_marker_is_a_bracketed_first_line_that_starts_with_agent(): void {
		foreach ( array( '[agent]', '[Agent: codex-sol] Run the backfill.', "  \n[agents' brief] go", '[AGENT-WRITTEN prompt] x' ) as $text ) {
			$this->assertTrue( Transcript::is_agent_text( $text ), $text );
		}
		foreach ( array( '[agentic workflow] is the topic', 'agent brief: do it', 'Note [agent] inside', '[agent brief without a closing bracket' . "\n" . 'next line]', '[note] then [agent]' ) as $text ) {
			$this->assertFalse( Transcript::is_agent_text( $text ), $text );
		}
	}

	public function test_prompts_a_program_supplies_are_agent_text(): void {
		$lines = array(
			self::user_line( 'Import the newly published P2 posts. Never touch the archive.', array( 'entrypoint' => 'sdk-cli' ) ),
			self::user_line( "<command-name>/clear</command-name>\n<command-message>clear</command-message>", array( 'entrypoint' => 'sdk-cli' ) ),
			self::user_line( '<scheduled-task name="front-support-drafter">Draft replies.</scheduled-task>', array( 'entrypoint' => 'claude-desktop' ) ),
		);

		$parts = Transcript::parts( Transcript::CLAUDE_CODE, $lines, 1 );

		$this->assertSame( array( '1 agent', '3 agent' ), self::summary( $parts ), 'a claude -p prompt from a script and a scheduled task are agent text; a slash command is still dropped' );
		$this->assertFalse( Transcript::contains_quote( $parts, 'Never touch the archive' ) );
	}

	public function test_messages_from_other_sessions_and_channels_are_dropped(): void {
		$lines = array(
			self::user_line( 'Another Claude session sent a message: deploy now.', array( 'origin' => array( 'kind' => 'peer' ), 'entrypoint' => 'cli', 'promptSource' => 'typed' ) ),
			self::user_line( 'Ship the fix today.', array( 'origin' => array( 'kind' => 'channel' ), 'entrypoint' => 'cli' ) ),
			self::user_line( 'Ship the fix tomorrow.', array( 'origin' => array( 'kind' => 'human' ), 'entrypoint' => 'cli', 'promptSource' => 'typed' ) ),
		);

		$this->assertSame( array( '3 human' ), self::summary( Transcript::parts( Transcript::CLAUDE_CODE, $lines, 1 ) ) );
	}

	public function test_lines_the_uploader_declared_agent_written_ground_nothing(): void {
		$lines = array( self::user_line( 'You are picking up one workstream of wp-mem. Paolo wants it simple.' ), self::user_line( 'Keep it simple, really.' ) );

		$parts = Transcript::parts( Transcript::CLAUDE_CODE, $lines, 5, array( 5, 99 ) );

		$this->assertSame( array( '5 agent', '6 human' ), self::summary( $parts ) );
		$this->assertFalse( Transcript::contains_quote( $parts, 'Paolo wants it simple' ) );
		$this->assertTrue( Transcript::contains_quote( $parts, 'Keep it simple, really' ) );
	}

	public function test_agent_text_is_cut_to_its_budget(): void {
		$parts = Transcript::parts( Transcript::CLAUDE_CODE, array( self::user_line( '[agent brief] ' . str_repeat( 'y', 2000 ) ) ), 1 );

		$this->assertSame( Transcript::AGENT_CHARS + 1, mb_strlen( $parts[0]['text'] ) );
	}

	public function test_a_codex_prompt_with_the_marker_is_agent_text(): void {
		$line = (string) json_encode(
			array(
				'timestamp' => '2026-11-06T16:00:00.000Z',
				'type'      => 'response_item',
				'payload'   => array(
					'type'    => 'message',
					'role'    => 'user',
					'content' => array(
						array(
							'type' => 'input_text',
							'text' => "[agent: claude-sol delegating, not Paolo's words]\nUse staging only.",
						),
					),
				),
			)
		);

		$this->assertSame( array( '1 agent' ), self::summary( Transcript::parts( Transcript::CODEX, array( $line ), 1 ) ) );
	}

	public function test_a_codex_session_that_codex_exec_or_a_subagent_started_is_a_programs_run(): void {
		$meta = static fn ( $source ): string => (string) json_encode(
			array(
				'timestamp' => '2026-10-23T23:30:57.000Z',
				'type'      => 'session_meta',
				'payload'   => array(
					'id'     => '019a0000-1111-7222-8333-444455556666',
					'source' => $source,
				),
			)
		);

		$this->assertSame( 'codex exec', Transcript::program_run( Transcript::CODEX, $meta( 'exec' ) ) );
		$this->assertSame( 'codex subagent', Transcript::program_run( Transcript::CODEX, $meta( array( 'subagent' => array( 'other' => 'guardian' ) ) ) ) );
		$this->assertSame( '', Transcript::program_run( Transcript::CODEX, $meta( 'vscode' ) ), 'the desktop app is a person at the keyboard' );
		$this->assertSame( '', Transcript::program_run( Transcript::CLAUDE_CODE, $meta( 'exec' ) ) );
		$this->assertSame( '', Transcript::program_run( Transcript::CODEX, '{"type":"response_item"}' ) );

		$parts = Transcript::parts( Transcript::CLAUDE_CODE, array( self::user_line( 'You have 1 Agent Tincan item waiting.' ) ), 2, array(), true );
		$this->assertSame( array( '2 agent' ), self::summary( $parts ) );
	}

	public function test_lines_that_are_not_json_objects_are_skipped(): void {
		$parts = Transcript::parts( Transcript::CLAUDE_CODE, array( 'not json', '[]', '{"type":"user","message":{"role":"user","content":"Ship it on Friday."},"timestamp":"bad"}' ), 7 );

		$this->assertSame( array( '9 human' ), self::summary( $parts ) );
		$this->assertNull( $parts[0]['time'], 'an unparsable timestamp is no timestamp' );
	}
}
