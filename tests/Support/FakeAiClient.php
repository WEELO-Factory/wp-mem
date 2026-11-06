<?php
/**
 * An AI client that replays queued replies and records every call.
 *
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem\Tests\Support;

use WP_Error;
use WpMem\AiClient;

final class FakeAiClient extends AiClient {

	/** @var list<array{system: string, prompt: string, schema: array<string, mixed>, tier: string}> */
	public array $calls = array();

	/** @var list<array<string, mixed>|WP_Error> */
	public array $replies = array();

	public bool $available = true;

	public function ready(): bool {
		return $this->available;
	}

	public function json( string $system, string $prompt, array $schema, string $tier, int $max_tokens = self::MAX_OUTPUT_TOKENS ): array|WP_Error {
		$this->calls[] = array(
			'system'     => $system,
			'prompt'     => $prompt,
			'schema'     => $schema,
			'tier'       => $tier,
			'max_tokens' => $max_tokens,
		);
		return array_shift( $this->replies ) ?? new WP_Error( 'fake_empty', 'No reply was queued.' );
	}

	/**
	 * A replayed reply from tests/fixtures/dream/<name>.json.
	 *
	 * @return array{data: array<string, mixed>, model: string, tokens_in: int, tokens_out: int, cost_usd: ?float}
	 */
	public static function fixture( string $name ): array {
		$fixture = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/dream/' . $name . '.json' ), true );
		return array(
			'data'       => $fixture['data'],
			'model'      => $fixture['model'],
			'tokens_in'  => $fixture['tokens_in'],
			'tokens_out' => $fixture['tokens_out'],
			'cost_usd'   => null,
		);
	}
}
