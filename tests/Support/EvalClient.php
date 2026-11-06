<?php
/**
 * The AI client of the fixture evals (D13): it replays the replies a real model gave,
 * recorded in tests/fixtures/eval/<name>.json, and with WPMEM_EVAL_RECORD=1 it asks the
 * models again and records what they say.
 *
 * Recording runs the Claude Code CLI, cheap tier on Haiku and mid tier on Sonnet, as the
 * site's preferences do: restricted, with no tools, no MCP server, no session saved (so no
 * capture hook sees it), and billed to the claude.ai login rather than an API key in the
 * shell. Each recorded reply keeps the hash of the prompt it answered; when a prompt changes,
 * the replay fails and asks for a new recording, so an eval never checks new code against a
 * reply to an old prompt.
 *
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem\Tests\Support;

use WP_Error;
use WpMem\AiClient;

final class EvalClient extends AiClient {

	public const RECORD_ENV = 'WPMEM_EVAL_RECORD';

	/** @var list<array{system: string, prompt: string, schema: array<string, mixed>, tier: string}> */
	public array $calls = array();

	/** @var list<array<string, mixed>> */
	private array $replies = array();

	/** @var list<array<string, mixed>> */
	private array $recorded = array();

	private bool $record;

	public function __construct( private string $name ) {
		$this->record = '1' === getenv( self::RECORD_ENV );
		if ( ! $this->record && is_readable( $this->path() ) ) {
			$this->replies = (array) ( json_decode( (string) file_get_contents( $this->path() ), true )['replies'] ?? array() );
		}
	}

	public function recording(): bool {
		return $this->record;
	}

	public function ready(): bool {
		return true;
	}

	public function json( string $system, string $prompt, array $schema, string $tier, int $max_tokens = self::MAX_OUTPUT_TOKENS ): array|WP_Error {
		$this->calls[] = array(
			'system' => $system,
			'prompt' => $prompt,
			'schema' => $schema,
			'tier'   => $tier,
		);
		$hash = hash( 'sha256', $system . "\n" . $prompt . "\n" . (string) json_encode( $schema ) );
		if ( ! $this->record ) {
			$reply = array_shift( $this->replies );
			if ( null === $reply ) {
				return new WP_Error( 'eval_no_recording', sprintf( 'No recorded reply for call %d of %s: record with %s=1.', count( $this->calls ), $this->name, self::RECORD_ENV ) );
			}
			if ( $hash !== ( $reply['prompt_sha256'] ?? '' ) ) {
				return new WP_Error( 'eval_prompt_changed', sprintf( 'Call %d of %s sends a prompt the recording did not answer: record again with %s=1.', count( $this->calls ), $this->name, self::RECORD_ENV ) );
			}
			return array(
				'data'       => $reply['data'],
				'model'      => $reply['model'],
				'tokens_in'  => $reply['tokens_in'],
				'tokens_out' => $reply['tokens_out'],
				'cost_usd'   => null,
			);
		}
		$reply = self::ask( $system, $prompt, $schema, $tier );
		if ( ! $reply instanceof WP_Error ) {
			$this->recorded[] = array( 'prompt_sha256' => $hash ) + $reply;
		}
		return $reply;
	}

	/**
	 * Writes what this run recorded; a replay writes nothing.
	 */
	public function save(): void {
		if ( ! $this->record ) {
			return;
		}
		file_put_contents(
			$this->path(),
			json_encode(
				array(
					'note'        => 'Real replies for the ' . $this->name . ' eval, recorded with ' . self::RECORD_ENV . '=1. Do not edit by hand.',
					'recorded_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
					'replies'     => $this->recorded,
				),
				JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
			) . "\n"
		);
	}

	private function path(): string {
		return dirname( __DIR__ ) . '/fixtures/eval/' . $this->name . '.json';
	}

	/**
	 * One structured reply from the Claude Code CLI.
	 *
	 * @param array<string, mixed> $schema
	 * @return array{data: array<string, mixed>, model: string, tokens_in: int, tokens_out: int, cost_usd: ?float}|WP_Error
	 */
	private static function ask( string $system, string $prompt, array $schema, string $tier ): array|WP_Error {
		$cwd = sys_get_temp_dir() . '/wpmem-eval-' . bin2hex( random_bytes( 4 ) );
		mkdir( $cwd, 0700 );
		$command = array( 'env', '-u', 'ANTHROPIC_API_KEY', 'claude', '-p', '--restricted', '--strict-mcp-config', '--tools', '', '--no-session-persistence', '--model', self::TIER_MID === $tier ? 'sonnet' : 'haiku', '--system-prompt', $system, '--json-schema', (string) json_encode( $schema ), '--output-format', 'json' );
		$process = proc_open(
			$command,
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			$cwd
		);
		if ( ! is_resource( $process ) ) {
			return new WP_Error( 'eval_cli', 'Could not start the claude CLI.' );
		}
		fwrite( $pipes[0], $prompt );
		fclose( $pipes[0] );
		$out = (string) stream_get_contents( $pipes[1] );
		$err = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		proc_close( $process );
		rmdir( $cwd );
		$result = json_decode( $out, true );
		if ( ! is_array( $result ) || ! empty( $result['is_error'] ) || ! is_array( $result['structured_output'] ?? null ) ) {
			return new WP_Error( 'eval_cli', 'The claude CLI gave no structured reply: ' . mb_substr( '' === trim( $out ) ? $err : $out, 0, 500 ) );
		}
		// The CLI may use a small model of its own as well: credit the one asked for.
		$usage = (array) ( $result['modelUsage'] ?? array() );
		$alias = self::TIER_MID === $tier ? 'sonnet' : 'haiku';
		$model = (string) ( current( array_filter( array_keys( $usage ), static fn ( $key ): bool => str_contains( (string) $key, $alias ) ) ) ?: array_key_first( $usage ) );
		$used  = (array) ( $usage[ $model ] ?? array() );
		return array(
			'data'       => $result['structured_output'],
			'model'      => $model,
			'tokens_in'  => (int) ( $used['inputTokens'] ?? 0 ) + (int) ( $used['cacheReadInputTokens'] ?? 0 ) + (int) ( $used['cacheCreationInputTokens'] ?? 0 ),
			'tokens_out' => (int) ( $used['outputTokens'] ?? 0 ),
			'cost_usd'   => isset( $used['costUSD'] ) ? (float) $used['costUSD'] : null,
		);
	}
}
