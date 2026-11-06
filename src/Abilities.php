<?php
/**
 * The verbs, registered once as WordPress Abilities.
 *
 * Every door (REST at wp-abilities/v1, the MCP adapter's default server,
 * `wp memory` over SSH) calls `wp_get_ability()->execute()`, so schemas,
 * permission checks and label grounding run once, here. `definitions()` is
 * the one verb list: the CLI and the skill are checked against it.
 *
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem;

use WP_Error;
use WP_Post;

final class Abilities {

	public const CATEGORY   = 'wp-mem';
	public const SKILL_URI  = 'wp-mem://skill';
	public const SKILL_FILE = 'skills/wp-mem/SKILL.md';

	/** User meta set once an agent user has read the skill; until then replies offer it (eng review D9). */
	public const SKILL_SEEN_META = '_wpmem_skill_seen';

	public const SKILL_OFFER = 'wp-mem has a skill that explains its doors and rules: read the memory/skill resource over MCP, or run `wp --user=<you> memory skill` over SSH.';

	/** Kinds an agent may write; summaries and captures are the plugin's own. */
	private const WRITABLE_KINDS = array( 'event', 'fact', 'preference', 'decision', 'commitment', 'belief', 'procedure', 'guideline', 'note' );

	/** Origins an agent may assert; human_confirmed comes only from a human door. */
	private const ASSERTABLE_ORIGINS = array( 'inferred', 'tool_output', 'user_said' );

	public static function register(): void {
		add_action( 'wp_abilities_api_categories_init', array( self::class, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( self::class, 'register_abilities' ) );
	}

	public static function register_category(): void {
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => 'Agent memory',
				'description' => 'wp-mem: remember and read the memories of one person\'s agents.',
			)
		);
	}

	public static function register_abilities(): void {
		foreach ( self::definitions() as $name => $definition ) {
			wp_register_ability( $name, $definition );
		}
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		return array(
			'memory/remember'     => self::remember_definition(),
			'memory/capture'      => self::capture_definition(),
			'memory/get'          => self::get_definition(),
			'memory/context-pack' => self::context_pack_definition(),
			'memory/skill'        => self::skill_definition(),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function remember_definition(): array {
		return array(
			'label'               => 'Remember',
			'description'         => 'Store one memory as Markdown, byte for byte, with its provenance. A claim of user_said, standing_instruction or constraint needs a verbatim quote and the session id; until a hook capture of that session confirms the quote, the memory is stored as inferred (or fact) with the claim kept as asserted.',
			'category'            => self::CATEGORY,
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'content'           => array(
						'type'        => 'string',
						'minLength'   => 1,
						'description' => 'The memory as Markdown. Stored exactly as sent; block markup is refused.',
					),
					'title'             => array(
						'type'        => 'string',
						'maxLength'   => 200,
						'description' => 'One-line claim; defaults to the first line of the content.',
					),
					'kind'              => array(
						'type'    => 'string',
						'enum'    => self::WRITABLE_KINDS,
						'default' => 'fact',
					),
					'content_origin'    => array(
						'type'        => 'string',
						'enum'        => self::ASSERTABLE_ORIGINS,
						'default'     => 'inferred',
						'description' => 'user_said only for the human\'s own words, with quote and session_id.',
					),
					'use_class'         => array(
						'type'    => 'string',
						'enum'    => Model::USE_CLASSES,
						'default' => 'fact',
					),
					'quote'             => array(
						'type'        => 'string',
						'maxLength'   => 2000,
						'description' => 'The human\'s words, verbatim, when claiming user_said or an authority class.',
					),
					'session_id'        => array(
						'type'      => 'string',
						'maxLength' => 191,
					),
					'harness'           => array(
						'type'      => 'string',
						'maxLength' => 64,
					),
					'model'             => array(
						'type'      => 'string',
						'maxLength' => 128,
					),
					'confidence'        => array(
						'type'    => 'number',
						'minimum' => 0,
						'maximum' => 1,
					),
					'importance'        => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 5,
					),
					'source_url'        => array(
						'type'   => 'string',
						'format' => 'uri',
					),
					'source_ref'        => array(
						'type'      => 'string',
						'maxLength' => 191,
					),
					'valid_from'        => array(
						'type'        => 'string',
						'format'      => 'date-time',
						'description' => 'When the fact became true or the event happened; defaults to now.',
					),
					'client_request_id' => array(
						'type'        => 'string',
						'maxLength'   => 191,
						'description' => 'Idempotency key: a retry with the same key returns the first id.',
					),
				),
				'required'             => array( 'content' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'id'                => array( 'type' => 'integer' ),
					'status'            => array(
						'type' => 'string',
						'enum' => array( 'inserted', 'duplicate', 'quarantined' ),
					),
					'content_origin'    => array(
						'type' => 'string',
						'enum' => Model::ORIGINS,
					),
					'use_class'         => array(
						'type' => 'string',
						'enum' => Model::USE_CLASSES,
					),
					'unverified_origin' => array( 'type' => 'boolean' ),
					'reason'            => array( 'type' => 'string' ),
					'skill_offer'       => array( 'type' => 'string' ),
				),
				'required'   => array( 'id', 'status' ),
			),
			'execute_callback'    => array( self::class, 'remember' ),
			'permission_callback' => static fn (): bool => current_user_can( 'publish_memories' ),
			'meta'                => array(
				'public'       => true,
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => true,
				),
				'mcp'          => array( 'type' => 'tool' ),
			),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function capture_definition(): array {
		$integer = array( 'type' => 'integer' );
		return array(
			'label'               => 'Capture transcript lines',
			'description'         => 'Append transcript lines of one session to its capture, gzip compressed. A chunk must start right after the last line the capture holds; every reply names that line as held_through, so a caller resends from there. Hooks send raw gzip to POST /wp-json/memory/v1/capture; this ability takes the same bytes as base64 for doors without a raw body. A capture uploaded by an agent is digested like any other but never grounds user_said.',
			'category'            => self::CATEGORY,
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'harness'         => array(
						'type' => 'string',
						'enum' => Transcript::HARNESSES,
					),
					'session_id'      => array(
						'type'    => 'string',
						'pattern' => '^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$',
					),
					'first_line'      => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'last_line'       => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'sha256'          => array(
						'type'        => 'string',
						'pattern'     => '^[a-fA-F0-9]{64}$',
						'description' => 'sha256 of the uncompressed lines, newlines included.',
					),
					'body_base64'     => array(
						'type'        => 'string',
						'maxLength'   => 2796204,
						'description' => 'The lines, gzip then base64: at most 2 MB of gzip.',
					),
					'upload_token'    => array(
						'type'        => 'string',
						'pattern'     => '^[A-Za-z0-9]{32}$',
						'description' => 'Set by the upload route for its own request; valid nowhere else.',
					),
					'oversize_bytes'  => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => 'Declares lines too large to send, by their size; the capture keeps the gap visible.',
					),
					'failed_attempts' => array(
						'type'    => 'integer',
						'minimum' => 0,
					),
					'first_failure'   => array(
						'type'      => 'string',
						'maxLength' => 64,
					),
					'agent_lines'     => array(
						'type'        => 'array',
						'items'       => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'maxItems'    => 1000,
						'description' => 'Lines of this chunk an agent or a program wrote though they look typed, such as a brief without the agent marker: their text never grounds user_said.',
					),
					'backfill'        => array(
						'type'        => 'string',
						'pattern'     => '^(1|[0-9]{4}-[0-9]{2}-[0-9]{2})$',
						'description' => 'Set by a backfill: a capture it creates waits for the owner\'s release, and with a date, no day before it is dreamed.',
					),
				),
				'required'             => array( 'harness', 'session_id', 'first_line', 'last_line', 'sha256' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'status'       => array(
						'type' => 'string',
						'enum' => array( 'stored', 'duplicate', 'conflict', 'gap', 'overlap', 'oversize', 'rejected' ),
					),
					'capture_id'   => $integer,
					'held_through' => $integer,
					'chunk_id'     => $integer,
					'redactions'   => $integer,
					'reason'       => array( 'type' => 'string' ),
					'skill_offer'  => array( 'type' => 'string' ),
				),
				'required'   => array( 'status', 'capture_id', 'held_through' ),
			),
			'execute_callback'    => array( Capture::class, 'execute' ),
			'permission_callback' => static fn (): bool => current_user_can( 'capture_memories' ),
			'meta'                => array(
				'public'       => true,
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => true,
				),
				'mcp'          => array( 'type' => 'tool' ),
			),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function get_definition(): array {
		$string  = array( 'type' => 'string' );
		$integer = array( 'type' => 'integer' );
		return array(
			'label'               => 'Get a memory',
			'description'         => 'One memory by id: its Markdown exactly as stored, its status, provenance and links. Read a memory before acting on it.',
			'category'            => self::CATEGORY,
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				'required'             => array( 'id' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'id'                => $integer,
					'title'             => $string,
					'content'           => $string,
					'kind'              => $string,
					'status'            => $string,
					'space'             => $string,
					'content_origin'    => $string,
					'use_class'         => $string,
					'unverified_origin' => array( 'type' => 'boolean' ),
					'author'            => $string,
					'session_id'        => $string,
					'session_label'     => $string,
					'harness'           => $string,
					'model'             => $string,
					'source_url'        => $string,
					'source_ref'        => $string,
					'valid_from'        => $string,
					'valid_until'       => $string,
					'supersedes'        => $integer,
					'superseded_by'     => $integer,
					'contradicts'       => $integer,
					'contradiction'     => $string,
					'derived_from'      => array(
						'type'  => 'array',
						'items' => $integer,
					),
					'quarantine_reason' => $string,
					'date_gmt'          => $string,
					'modified_gmt'      => $string,
					'revisions'         => $integer,
					'skill_offer'       => $string,
				),
				'required'   => array( 'id', 'content', 'status' ),
			),
			'execute_callback'    => array( self::class, 'get' ),
			'permission_callback' => static fn (): bool => current_user_can( 'read_memories' ),
			'meta'                => array(
				'public'       => true,
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
				'mcp'          => array( 'type' => 'tool' ),
			),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function context_pack_definition(): array {
		return array(
			'label'               => 'Context pack',
			'description'         => 'What a new session reads first, as Markdown: every active constraint, standing instruction and commitment, the last three daily summaries, the memories since the last daily, and an index of the ids it cites. The header says when the pack is incomplete or the dreamer is behind. Fetch it at session start, and get an id before you act on it.',
			'category'            => self::CATEGORY,
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'budget_tokens' => array(
						'type'        => 'integer',
						'minimum'     => ContextPack::MIN_BUDGET,
						'maximum'     => ContextPack::MAX_BUDGET,
						'default'     => ContextPack::DEFAULT_BUDGET,
						'description' => 'Tokens the pack may fill; never-dropped items that do not fit are listed by id.',
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array( 'type' => 'string' ),
			'execute_callback'    => array( ContextPack::class, 'execute' ),
			'permission_callback' => static fn (): bool => current_user_can( 'read_memories' ),
			'meta'                => array(
				'public'       => true,
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
				'mcp'          => array( 'type' => 'tool' ),
			),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function skill_definition(): array {
		return array(
			'label'               => 'wp-mem skill',
			'description'         => 'How to use wp-mem: the doors, the abilities and the rules, as Markdown.',
			'category'            => self::CATEGORY,
			'output_schema'       => array( 'type' => 'string' ),
			'execute_callback'    => array( self::class, 'skill' ),
			'permission_callback' => static fn (): bool => current_user_can( 'read_memories' ),
			'meta'                => array(
				'public'       => true,
				'show_in_rest' => true,
				'uri'          => self::SKILL_URI,
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				),
				'mcp'          => array(
					'type'     => 'resource',
					'mimeType' => 'text/markdown',
				),
			),
		);
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|WP_Error
	 */
	public static function remember( array $input ): array|WP_Error {
		$asserted_origin = (string) ( $input['content_origin'] ?? 'inferred' );
		$asserted_class  = (string) ( $input['use_class'] ?? 'fact' );
		$result          = self::store(
			$input,
			// Only a hook capture of the session can confirm the quote (D17); a later chunk can still upgrade it.
			static fn (): bool => self::needs_human( $asserted_origin, $asserted_class )
				&& Capture::instance()->quote_confirmed( (string) ( $input['session_id'] ?? '' ), (string) ( $input['quote'] ?? '' ) ),
			array( 'session_label' => self::session_label() )
		);
		return $result instanceof WP_Error ? $result : self::with_offer( $result );
	}

	/**
	 * The one write path for memories: `remember` and stage 1 both land
	 * here, so validation, dedupe, grounding and the secrets quarantine run
	 * the same way for an agent and for the dreamer.
	 *
	 * @param array<string, mixed> $input        Fields as in remember's input schema.
	 * @param callable(): bool     $confirm      Whether the quote is confirmed; called only when needed.
	 * @param array<string, mixed> $meta         Extra meta, unprefixed.
	 * @param list<int>            $derived_from Posts the memory was distilled from.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function store( array $input, callable $confirm, array $meta = array(), array $derived_from = array() ): array|WP_Error {
		$content = (string) ( $input['content'] ?? '' );
		$invalid = Model::validate_body( $content );
		if ( null !== $invalid ) {
			return $invalid;
		}

		$valid_from = self::utc_timestamp( $input['valid_from'] ?? null );
		if ( $valid_from instanceof WP_Error ) {
			return $valid_from;
		}

		$hash              = Model::content_hash( $content );
		$client_request_id = (string) ( $input['client_request_id'] ?? '' );
		$existing          = '' !== $client_request_id ? self::find_one( 'client_request_id', $client_request_id ) : null;
		$existing        ??= self::find_one( 'content_hash', $hash );
		if ( null !== $existing ) {
			return array(
				'id'     => $existing,
				'status' => 'duplicate',
			);
		}

		$asserted_origin = (string) ( $input['content_origin'] ?? 'inferred' );
		$asserted_class  = (string) ( $input['use_class'] ?? 'fact' );
		$grounded        = self::ground( $asserted_origin, $asserted_class, self::needs_human( $asserted_origin, $asserted_class ) && $confirm() );

		$title   = trim( (string) ( $input['title'] ?? '' ) );
		$title   = '' !== $title ? $title : Model::title_from_body( $content );
		$secrets = Secrets::find( $content . "\n" . $title . "\n" . (string) ( $input['quote'] ?? '' ) );
		$status  = array() === $secrets ? 'publish' : 'quarantine';
		$reason  = array() === $secrets ? '' : 'secret_like:' . implode( ',', $secrets );

		$meta = array_merge(
			array(
				'kind'               => (string) ( $input['kind'] ?? 'fact' ),
				'content_origin'     => $grounded['content_origin'],
				'use_class'          => $grounded['use_class'],
				'asserted_origin'    => $asserted_origin,
				'asserted_use_class' => $asserted_class,
				'unverified_origin'  => $grounded['unverified_origin'],
				'quote'              => (string) ( $input['quote'] ?? '' ),
				'session_id'         => (string) ( $input['session_id'] ?? '' ),
				'session_label'      => '',
				'harness'            => (string) ( $input['harness'] ?? '' ),
				'model'              => (string) ( $input['model'] ?? '' ),
				'source_url'         => (string) ( $input['source_url'] ?? '' ),
				'source_ref'         => (string) ( $input['source_ref'] ?? '' ),
				'client_request_id'  => $client_request_id,
				'content_hash'       => $hash,
				'valid_from'         => gmdate( 'Y-m-d\TH:i:s\Z', $valid_from ),
				'quarantine_reason'  => $reason,
			),
			$meta
		);
		if ( isset( $input['confidence'] ) ) {
			$meta['confidence'] = (float) $input['confidence'];
		}
		if ( isset( $input['importance'] ) ) {
			$meta['importance'] = (int) $input['importance'];
		}

		// post_date is when it happened, but never later than now: a future date would make it a scheduled post.
		$date_gmt = gmdate( 'Y-m-d H:i:s', min( $valid_from, time() ) );
		$id       = wp_insert_post(
			wp_slash(
				array(
					'post_type'      => Model::POST_TYPE,
					'post_status'    => $status,
					'post_title'     => $title,
					'post_content'   => $content,
					'post_author'    => get_current_user_id(),
					'post_date_gmt'  => $date_gmt,
					'post_date'      => get_date_from_gmt( $date_gmt ),
					'comment_status' => 'closed',
					'ping_status'    => 'closed',
					'meta_input'     => self::prefixed( $meta ),
				)
			),
			true
		);
		if ( $id instanceof WP_Error ) {
			return $id;
		}
		wp_set_object_terms( (int) $id, Model::DEFAULT_SPACE, Model::SPACE_TAXONOMY );
		foreach ( array_unique( array_map( 'intval', $derived_from ) ) as $source_id ) {
			add_post_meta( (int) $id, Model::meta_key( 'derived_from' ), $source_id );
		}

		$result = array(
			'id'                => (int) $id,
			'status'            => 'publish' === $status ? 'inserted' : 'quarantined',
			'content_origin'    => $grounded['content_origin'],
			'use_class'         => $grounded['use_class'],
			'unverified_origin' => $grounded['unverified_origin'],
		);
		if ( '' !== $reason ) {
			$result['reason'] = $reason;
		}
		return $result;
	}

	/**
	 * The grounding rule (premise 4, eng review D17): `user_said`, and the
	 * standing_instruction and constraint classes, stand only when the quote
	 * was found in a human-typed turn of a hook capture of the session.
	 * Otherwise the claim is lowered and flagged, never refused.
	 *
	 * @return array{content_origin: string, use_class: string, unverified_origin: bool}
	 */
	public static function ground( string $asserted_origin, string $asserted_class, bool $quote_confirmed ): array {
		if ( ! self::needs_human( $asserted_origin, $asserted_class ) || $quote_confirmed ) {
			return array(
				'content_origin'    => $asserted_origin,
				'use_class'         => $asserted_class,
				'unverified_origin' => false,
			);
		}
		return array(
			'content_origin'    => 'user_said' === $asserted_origin ? 'inferred' : $asserted_origin,
			'use_class'         => in_array( $asserted_class, Model::AUTHORITY_CLASSES, true ) ? 'fact' : $asserted_class,
			'unverified_origin' => true,
		);
	}

	public static function needs_human( string $origin, string $use_class ): bool {
		return 'user_said' === $origin || in_array( $use_class, Model::AUTHORITY_CLASSES, true );
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get( array $input ): array|WP_Error {
		$post = get_post( (int) ( $input['id'] ?? 0 ) );
		if ( ! $post instanceof WP_Post || Model::POST_TYPE !== $post->post_type ) {
			return new WP_Error( 'wpmem_not_found', 'No memory has that id.', array( 'status' => 404 ) );
		}
		return self::with_offer( self::to_array( $post ) );
	}

	public static function skill(): string|WP_Error {
		$path = dirname( PLUGIN_FILE ) . '/' . self::SKILL_FILE;
		$text = is_readable( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $text ) {
			return new WP_Error( 'wpmem_skill_missing', 'The skill file is missing from this build.', array( 'status' => 500 ) );
		}
		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			update_user_meta( $user_id, self::SKILL_SEEN_META, gmdate( 'Y-m-d\TH:i:s\Z' ) );
		}
		return $text;
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function to_array( WP_Post $post ): array {
		$id    = (int) $post->ID;
		$meta  = static fn ( string $name ): string => (string) get_post_meta( $id, Model::meta_key( $name ), true );
		$user  = get_userdata( (int) $post->post_author );
		$space = wp_get_object_terms( $id, Model::SPACE_TAXONOMY, array( 'fields' => 'slugs' ) );

		return array(
			'id'                => $id,
			'title'             => $post->post_title,
			'content'           => $post->post_content,
			'kind'              => $meta( 'kind' ),
			'status'            => $post->post_status,
			'space'             => is_array( $space ) && isset( $space[0] ) ? (string) $space[0] : '',
			'content_origin'    => $meta( 'content_origin' ),
			'use_class'         => $meta( 'use_class' ),
			'unverified_origin' => '1' === $meta( 'unverified_origin' ),
			'author'            => $user ? (string) $user->user_login : '',
			'session_id'        => $meta( 'session_id' ),
			'session_label'     => $meta( 'session_label' ),
			'harness'           => $meta( 'harness' ),
			'model'             => $meta( 'model' ),
			'source_url'        => $meta( 'source_url' ),
			'source_ref'        => $meta( 'source_ref' ),
			'valid_from'        => $meta( 'valid_from' ),
			'valid_until'       => $meta( 'valid_until' ),
			'supersedes'        => (int) $meta( 'supersedes' ),
			'superseded_by'     => (int) $meta( 'superseded_by' ),
			'contradicts'       => (int) $meta( 'contradicts' ),
			'contradiction'     => $meta( 'contradiction' ),
			'derived_from'      => array_map( 'intval', (array) get_post_meta( $id, Model::meta_key( 'derived_from' ), false ) ),
			'quarantine_reason' => $meta( 'quarantine_reason' ),
			'date_gmt'          => $post->post_date_gmt,
			'modified_gmt'      => $post->post_modified_gmt,
			'revisions'         => count( wp_get_post_revisions( $id, array( 'fields' => 'ids' ) ) ),
		);
	}

	/**
	 * Adds the one-line skill offer until the calling agent user has read the skill.
	 *
	 * @param array<string, mixed> $result
	 * @return array<string, mixed>
	 */
	public static function with_offer( array $result ): array {
		$user_id = get_current_user_id();
		if ( $user_id > 0 && '' === (string) get_user_meta( $user_id, self::SKILL_SEEN_META, true ) ) {
			$result['skill_offer'] = self::SKILL_OFFER;
		}
		return $result;
	}

	private static function find_one( string $meta_name, string $value ): ?int {
		$ids = get_posts(
			array(
				'post_type'              => Model::POST_TYPE,
				'post_status'            => array( 'publish', 'draft', 'quarantine' ),
				'meta_key'               => Model::meta_key( $meta_name ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'             => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'fields'                 => 'ids',
				'numberposts'            => 1,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
			)
		);
		return isset( $ids[0] ) ? (int) $ids[0] : null;
	}

	private static function utc_timestamp( mixed $value ): int|WP_Error {
		if ( null === $value || '' === $value ) {
			return time();
		}
		$timestamp = strtotime( (string) $value );
		if ( false === $timestamp ) {
			return new WP_Error( 'wpmem_invalid_date', 'valid_from must be an ISO 8601 date-time.', array( 'status' => 400 ) );
		}
		return $timestamp;
	}

	/**
	 * The Application Password's name, `<host>/<session>`, when the request used one.
	 */
	public static function session_label(): string {
		$uuid = rest_get_authenticated_app_password();
		if ( ! is_string( $uuid ) || '' === $uuid ) {
			return '';
		}
		$password = \WP_Application_Passwords::get_user_application_password( get_current_user_id(), $uuid );
		return is_array( $password ) ? (string) ( $password['name'] ?? '' ) : '';
	}

	/**
	 * @param array<string, mixed> $meta
	 * @return array<string, mixed>
	 */
	private static function prefixed( array $meta ): array {
		$out = array();
		foreach ( $meta as $name => $value ) {
			$out[ Model::meta_key( $name ) ] = $value;
		}
		return $out;
	}
}
