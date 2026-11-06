<?php
/**
 * The dreamer's calls to a language model, through core's AI client.
 *
 * Wraps `wp_ai_client_prompt()` (WordPress 7.0+): a system instruction, one
 * prompt, a JSON schema for the reply, a model preference per tier, a request
 * timeout, two retries on transient failures, and the model id and token
 * counts of the call for the audit meta. Provider keys live in the Connectors
 * screen; this class never sees one. When no model accepts a JSON schema, the
 * call falls back to plain text with the schema in the prompt.
 *
 * Tests and the Playground smoke run replace it through `wpmem_ai_client`.
 *
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem;

use WP_Error;

class AiClient {

	public const TIER_CHEAP = 'cheap';
	public const TIER_MID   = 'mid';

	/**
	 * Preferred models per tier, best first. The builder falls back to any
	 * configured model that can generate text when none of these is available.
	 *
	 * @var array<string, list<string>>
	 */
	public const MODELS = array(
		self::TIER_CHEAP => array( 'claude-haiku-5-5' ),
		self::TIER_MID   => array( 'claude-sonnet-5-5' ),
	);

	public const TIMEOUT_SECONDS = 120.0;
	public const RETRIES         = 2;

	/**
	 * The most a reply may run to. A real stage-1 reply with twelve memories and
	 * a digest ran to about 5,100 tokens and was cut off at 4,096; a reply that
	 * hits the limit fails, and only the tokens generated are billed.
	 */
	public const MAX_OUTPUT_TOKENS = 16000;

	/** Error codes worth another attempt; anything else fails at once. */
	private const TRANSIENT = array( 'prompt_network_error', 'prompt_upstream_server_error', 'wpmem_ai_json' );

	public static function make(): self {
		/**
		 * Replaces the AI client, for tests and offline runs.
		 *
		 * @param AiClient|null $client
		 */
		$client = apply_filters( 'wpmem_ai_client', null );
		return $client instanceof self ? $client : new self();
	}

	/**
	 * Whether a connected provider can generate text. Until one is connected in
	 * Settings, Connectors, dreaming waits instead of spending its units' attempts.
	 */
	public function ready(): bool {
		if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
			return false;
		}
		try {
			return true === wp_ai_client_prompt( 'Is text generation available?' )->is_supported_for_text_generation();
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * @param array<string, mixed> $schema JSON schema of the reply object.
	 * @return array{data: array<string, mixed>, model: string, tokens_in: int, tokens_out: int, cost_usd: ?float}|WP_Error
	 */
	public function json( string $system, string $prompt, array $schema, string $tier, int $max_tokens = self::MAX_OUTPUT_TOKENS ): array|WP_Error {
		if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
			return new WP_Error( 'wpmem_ai_unavailable', 'Dreaming needs the WordPress AI client (WordPress 7.0 or later) and a provider connector.' );
		}
		$json_mode = true;
		$result    = null;
		for ( $attempt = 0; $attempt <= self::RETRIES; $attempt++ ) {
			$result = $this->attempt( $system, $prompt, $schema, $tier, $max_tokens, $json_mode );
			if ( ! $result instanceof WP_Error ) {
				return $result;
			}
			if ( $json_mode && self::no_json_model( $result ) ) {
				$json_mode = false;
				--$attempt;
				continue;
			}
			if ( ! self::is_transient( $result ) ) {
				break;
			}
			if ( $attempt < self::RETRIES ) {
				$this->pause( $attempt );
			}
		}
		return $result;
	}

	/**
	 * @param array<string, mixed> $schema
	 * @return array{data: array<string, mixed>, model: string, tokens_in: int, tokens_out: int, cost_usd: ?float}|WP_Error
	 */
	protected function attempt( string $system, string $prompt, array $schema, string $tier, int $max_tokens, bool $json_mode ): array|WP_Error {
		if ( ! $json_mode ) {
			$prompt .= "\n\nReply with one JSON object and nothing else. It must match this JSON schema:\n" . wp_json_encode( $schema );
		}
		$builder = wp_ai_client_prompt( $prompt )
			->using_system_instruction( $system )
			->using_max_tokens( $max_tokens );
		if ( $json_mode ) {
			$builder = $builder->as_json_response( $schema );
		}
		$models = $this->models( $tier );
		if ( array() !== $models ) {
			$builder = $builder->using_model_preference( ...$models );
		}
		$options = '\WordPress\AiClient\Providers\Http\DTO\RequestOptions';
		if ( class_exists( $options ) ) {
			$builder = $builder->using_request_options( $options::fromArray( array( 'timeout' => self::TIMEOUT_SECONDS ) ) );
		}

		$result = $builder->generate_text_result();
		if ( $result instanceof WP_Error ) {
			return $result;
		}
		if ( ! is_object( $result ) || ! method_exists( $result, 'toText' ) ) {
			return new WP_Error( 'wpmem_ai_reply', 'The AI client returned no text result.' );
		}
		$data = self::decode( (string) $result->toText() );
		if ( null === $data ) {
			return new WP_Error( 'wpmem_ai_json', 'The model did not reply with a JSON object.' );
		}

		$usage      = method_exists( $result, 'getTokenUsage' ) ? $result->getTokenUsage() : null;
		$tokens_in  = is_object( $usage ) ? (int) $usage->getPromptTokens() : 0;
		$tokens_out = is_object( $usage ) ? (int) $usage->getCompletionTokens() : 0;
		$metadata   = method_exists( $result, 'getModelMetadata' ) ? $result->getModelMetadata() : null;
		$model      = is_object( $metadata ) && method_exists( $metadata, 'getId' ) ? (string) $metadata->getId() : '';

		return array(
			'data'       => $data,
			'model'      => $model,
			'tokens_in'  => $tokens_in,
			'tokens_out' => $tokens_out,
			'cost_usd'   => self::cost( $model, $tokens_in, $tokens_out ),
		);
	}

	/**
	 * @return list<string>
	 */
	protected function models( string $tier ): array {
		/**
		 * Preferred model ids per tier, best first.
		 *
		 * @param array<string, list<string>> $models
		 */
		$models = (array) apply_filters( 'wpmem_model_preferences', self::MODELS );
		return array_values( array_filter( (array) ( $models[ $tier ] ?? array() ), 'is_string' ) );
	}

	/**
	 * The call's cost in US dollars when a price is configured for the model,
	 * otherwise null: prices change, so the plugin ships none.
	 */
	public static function cost( string $model, int $tokens_in, int $tokens_out ): ?float {
		/**
		 * Prices per million tokens: model id => array( 'input' => float, 'output' => float ).
		 *
		 * @param array<string, array{input: float, output: float}> $prices
		 */
		$prices = (array) apply_filters( 'wpmem_model_prices', array() );
		if ( ! isset( $prices[ $model ]['input'], $prices[ $model ]['output'] ) ) {
			return null;
		}
		return round( ( $tokens_in * (float) $prices[ $model ]['input'] + $tokens_out * (float) $prices[ $model ]['output'] ) / 1000000, 6 );
	}

	/**
	 * A JSON object from a reply, tolerating code fences and prose around it.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function decode( string $text ): ?array {
		$text = trim( $text );
		if ( 1 === preg_match( '/^```(?:json)?\s*(.*?)\s*```$/s', $text, $match ) ) {
			$text = $match[1];
		}
		$data = json_decode( $text, true );
		if ( ! is_array( $data ) ) {
			$start = strpos( $text, '{' );
			$end   = strrpos( $text, '}' );
			if ( false === $start || false === $end || $end <= $start ) {
				return null;
			}
			$data = json_decode( substr( $text, $start, $end - $start + 1 ), true );
		}
		return is_array( $data ) && ! array_is_list( $data ) ? $data : null;
	}

	public static function is_transient( WP_Error $error ): bool {
		if ( in_array( $error->get_error_code(), self::TRANSIENT, true ) ) {
			return true;
		}
		$data = $error->get_error_data();
		return 'prompt_client_error' === $error->get_error_code() && is_array( $data ) && in_array( (int) ( $data['status'] ?? 0 ), array( 408, 429 ), true );
	}

	private static function no_json_model( WP_Error $error ): bool {
		return 'prompt_invalid_argument' === $error->get_error_code() && str_contains( $error->get_error_message(), 'No models found' );
	}

	protected function pause( int $attempt ): void {
		sleep( 2 ** ( $attempt + 1 ) );
	}
}
