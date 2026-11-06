<?php
/**
 * The memory post type and the rules that keep its body byte-exact.
 *
 * Owns the `memory` post type, its statuses, meta and taxonomies, the `agent`
 * and `capture_hook` roles and the capability map, Markdown rendering into
 * `post_content_filtered`, and the save path: KSES never touches a memory
 * body, block markup is refused rather than converted, summary bodies belong
 * to the machine, and nothing is ever deleted (forgetting is a status).
 *
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem;

use League\CommonMark\GithubFlavoredMarkdownConverter;
use WP_Error;
use WP_Post;

final class Model {

	public const POST_TYPE       = 'memory';
	public const SPACE_TAXONOMY  = 'memory_space';
	public const PERIOD_TAXONOMY = 'memory_period';
	public const DEFAULT_SPACE   = 'shared';
	public const ROLE_AGENT      = 'agent';
	public const ROLE_HOOK       = 'capture_hook';
	public const META_PREFIX     = '_wpmem_';
	public const VERSION_OPTION  = 'wpmem_model_version';

	/** Bump when roles, capabilities, seeded terms or tables change; deploys run no activation hook. */
	public const MODEL_VERSION = 3;

	public const KINDS = array( 'event', 'fact', 'preference', 'decision', 'commitment', 'belief', 'procedure', 'guideline', 'note', 'summary', 'capture' );

	/** Kinds only the plugin itself writes. */
	public const MACHINE_KINDS = array( 'summary', 'capture' );

	/** Provenance, weakest first: the order the authority ceilings use. */
	public const ORIGINS = array( 'inferred', 'tool_output', 'user_said', 'human_confirmed' );

	public const USE_CLASSES = array( 'fact', 'observation', 'standing_instruction', 'constraint' );

	/** Use classes that must descend from a human source (premise 4). */
	public const AUTHORITY_CLASSES = array( 'standing_instruction', 'constraint' );

	/** Statuses besides `publish` and `draft`. */
	public const STATUSES = array( 'superseded', 'retired', 'quarantine' );

	/**
	 * Single-valued meta: name => register_meta type. Stored under META_PREFIX.
	 *
	 * @var array<string, string>
	 */
	public const META = array(
		'kind'               => 'string',
		'content_origin'     => 'string',
		'use_class'          => 'string',
		'asserted_origin'    => 'string',
		'asserted_use_class' => 'string',
		'unverified_origin'  => 'boolean',
		'quote'              => 'string',
		'confidence'         => 'number',
		'importance'         => 'integer',
		'session_id'         => 'string',
		'session_label'      => 'string',
		'harness'            => 'string',
		'model'              => 'string',
		'source_url'         => 'string',
		'source_ref'         => 'string',
		'client_request_id'  => 'string',
		'content_hash'       => 'string',
		'supersedes'         => 'integer',
		'superseded_by'      => 'integer',
		// A conflict stage 1 found but could not settle: the other memory and why (weaker_provenance, same_time).
		'contradicts'        => 'integer',
		'contradiction'      => 'string',
		'valid_from'         => 'string',
		'valid_until'        => 'string',
		'redactions'         => 'integer',
		'quarantine_reason'  => 'string',
		// Captures: identity, uploader class (D17), what the chunk table holds, gap reports (D12).
		'source'             => 'string',
		'capture_key'        => 'string',
		'held_through'       => 'integer',
		'last_seq'           => 'integer',
		'failed_attempts'    => 'integer',
		'last_gap'           => 'string',
		'agent_lines'        => 'string',
		'program_run'        => 'string',
		// Backfilled captures: held for the owner's review, and the first day dreamed.
		'hold'               => 'string',
		'dream_from'         => 'string',
		// Memories written by the dreamer: the unit that wrote them.
		'dream_unit'         => 'integer',
		// Summaries: period, structured output and audit meta.
		'period'             => 'string',
		'summary_json'       => 'string',
		'prompt_version'     => 'string',
		'input_hash'         => 'string',
		'tokens_in'          => 'integer',
		'tokens_out'         => 'integer',
		'validation'         => 'string',
		// A re-dream the guard, the validator or the judge rejected: why, and its revision.
		'redream_rejected'   => 'string',
	);

	/**
	 * Multi-valued meta, one row per value, so "what derives from X" is one query.
	 *
	 * @var array<string, string>
	 */
	public const MULTI_META = array(
		'derived_from' => 'integer',
		'summarizes'   => 'integer',
	);

	/**
	 * Primitive capabilities per role. No role receives a delete capability.
	 *
	 * @var array<string, list<string>>
	 */
	private const CAPS = array(
		'administrator' => array( 'read_memories', 'read_private_memories', 'publish_memories', 'capture_memories', 'edit_memories', 'edit_others_memories', 'edit_published_memories', 'edit_private_memories' ),
		self::ROLE_AGENT => array( 'read', 'read_memories', 'read_private_memories', 'publish_memories', 'capture_memories' ),
		self::ROLE_HOOK  => array( 'read', 'capture_memories' ),
	);

	private static bool $machine_write = false;

	private static ?GithubFlavoredMarkdownConverter $converter = null;

	public static function register(): void {
		add_action( 'init', array( self::class, 'register_types' ), 5 );
		add_action( 'init', array( self::class, 'maybe_upgrade' ), 20 );
		add_filter( 'wp_insert_post_data', array( self::class, 'filter_insert_data' ), 99, 4 );
		add_filter( 'wp_insert_post_empty_content', array( self::class, 'refuse_block_markup' ), 10, 2 );
		add_filter( 'map_meta_cap', array( self::class, 'map_meta_cap' ), 10, 4 );
		add_filter( 'pre_delete_post', array( self::class, 'refuse_deletion' ), 10, 2 );
		add_filter( 'pre_trash_post', array( self::class, 'refuse_deletion' ), 10, 2 );
		add_filter( 'use_block_editor_for_post_type', array( self::class, 'disable_block_editor' ), 10, 2 );
		add_filter( 'wp_' . self::POST_TYPE . '_revisions_to_keep', static fn (): int => -1 );
	}

	public static function activate(): void {
		self::register_types();
		self::upgrade();
	}

	/**
	 * Re-syncs roles and seeded terms when MODEL_VERSION moves: a GitHub
	 * deploy replaces the files but never fires the activation hook.
	 */
	public static function maybe_upgrade(): void {
		if ( (int) get_option( self::VERSION_OPTION, 0 ) >= self::MODEL_VERSION ) {
			return;
		}
		self::upgrade();
	}

	private static function upgrade(): void {
		Store\Schema::install();
		self::sync_roles();
		if ( ! term_exists( self::DEFAULT_SPACE, self::SPACE_TAXONOMY ) ) {
			wp_insert_term(
				'Shared',
				self::SPACE_TAXONOMY,
				array(
					'slug'        => self::DEFAULT_SPACE,
					'description' => 'The default space: every agent reads and writes here.',
				)
			);
		}
		update_option( self::VERSION_OPTION, self::MODEL_VERSION, false );
	}

	public static function sync_roles(): void {
		add_role( self::ROLE_AGENT, 'Agent', array( 'read' => true ) );
		add_role( self::ROLE_HOOK, 'Capture hook', array( 'read' => true ) );
		foreach ( self::CAPS as $role_name => $caps ) {
			$role = get_role( $role_name );
			if ( null === $role ) {
				continue;
			}
			foreach ( $caps as $cap ) {
				$role->add_cap( $cap );
			}
		}
	}

	public static function register_types(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array(
					'name'          => 'Memories',
					'singular_name' => 'Memory',
					'menu_name'     => 'Memories',
					'all_items'     => 'All memories',
					'edit_item'     => 'Memory',
					'view_item'     => 'View memory',
					'search_items'  => 'Search memories',
					'not_found'     => 'No memories found.',
				),
				'description'         => 'Agent memories: Markdown bodies stored byte for byte, provenance in meta.',
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => true,
				'show_in_menu'        => true,
				'show_in_nav_menus'   => false,
				'show_in_admin_bar'   => false,
				// The abilities are the only door; a core REST route would bypass label grounding.
				'show_in_rest'        => false,
				'menu_icon'           => 'dashicons-database',
				'capability_type'     => array( 'memory', 'memories' ),
				'map_meta_cap'        => true,
				'capabilities'        => array(
					'read'         => 'read_memories',
					'create_posts' => 'do_not_allow',
				),
				// No `editor`: no editor may touch the Markdown bytes in the spike.
				'supports'            => array( 'title', 'author', 'revisions', 'comments' ),
				'hierarchical'        => false,
				'has_archive'         => false,
				'rewrite'             => false,
				'query_var'           => false,
				'can_export'          => true,
				'delete_with_user'    => false,
			)
		);

		$taxonomy_caps = array(
			'manage_terms' => 'manage_options',
			'edit_terms'   => 'manage_options',
			'delete_terms' => 'manage_options',
			'assign_terms' => 'publish_memories',
		);
		register_taxonomy(
			self::SPACE_TAXONOMY,
			self::POST_TYPE,
			array(
				'labels'            => array(
					'name'          => 'Spaces',
					'singular_name' => 'Space',
				),
				'hierarchical'      => true,
				'public'            => false,
				'show_ui'           => true,
				'show_in_rest'      => false,
				'show_admin_column' => true,
				'rewrite'           => false,
				'query_var'         => false,
				'capabilities'      => $taxonomy_caps,
			)
		);
		register_taxonomy(
			self::PERIOD_TAXONOMY,
			self::POST_TYPE,
			array(
				'labels'            => array(
					'name'          => 'Periods',
					'singular_name' => 'Period',
				),
				'hierarchical'      => false,
				'public'            => false,
				'show_ui'           => true,
				'show_in_rest'      => false,
				'show_admin_column' => true,
				'rewrite'           => false,
				'query_var'         => false,
				'capabilities'      => $taxonomy_caps,
			)
		);

		$status_labels = array(
			'superseded' => array( 'Superseded', 'Superseded <span class="count">(%s)</span>' ),
			'retired'    => array( 'Retired', 'Retired <span class="count">(%s)</span>' ),
			'quarantine' => array( 'Quarantine', 'Quarantine <span class="count">(%s)</span>' ),
		);
		foreach ( $status_labels as $status => [ $label, $count_label ] ) {
			register_post_status(
				$status,
				array(
					'label'                     => $label,
					'public'                    => false,
					'private'                   => true,
					'exclude_from_search'       => true,
					'show_in_admin_all_list'    => true,
					'show_in_admin_status_list' => true,
					'label_count'               => array(
						0          => $count_label,
						1          => $count_label,
						'singular' => $count_label,
						'plural'   => $count_label,
						'context'  => null,
						'domain'   => 'wp-mem',
					),
				)
			);
		}

		foreach ( self::META as $name => $type ) {
			register_post_meta(
				self::POST_TYPE,
				self::meta_key( $name ),
				array(
					'type'              => $type,
					'single'            => true,
					'show_in_rest'      => false,
					'revisions_enabled' => true,
				)
			);
		}
		foreach ( self::MULTI_META as $name => $type ) {
			register_post_meta(
				self::POST_TYPE,
				self::meta_key( $name ),
				array(
					'type'         => $type,
					'single'       => false,
					'show_in_rest' => false,
				)
			);
		}
	}

	/**
	 * Undoes `content_save_pre` (KSES and friends) for memories and their
	 * revisions, keeps summary bodies for the machine, and renders the HTML.
	 *
	 * @param array<string, mixed> $data                Slashed, sanitized post data.
	 * @param array<string, mixed> $postarr             Sanitized input.
	 * @param array<string, mixed> $unsanitized_postarr Input as the caller passed it (slashed).
	 * @return array<string, mixed>
	 */
	public static function filter_insert_data( array $data, array $postarr, array $unsanitized_postarr = array(), bool $update = false ): array {
		$post_type   = (string) ( $data['post_type'] ?? '' );
		$is_memory   = self::POST_TYPE === $post_type;
		$is_revision = 'revision' === $post_type
			&& ! empty( $data['post_parent'] )
			&& self::POST_TYPE === get_post_type( (int) $data['post_parent'] );

		if ( ! $is_memory && ! $is_revision ) {
			return $data;
		}

		if ( array_key_exists( 'post_content', $unsanitized_postarr ) ) {
			$data['post_content'] = $unsanitized_postarr['post_content'];
		}

		if ( $is_memory ) {
			$id = (int) ( $postarr['ID'] ?? 0 );
			if ( $update && $id > 0 && ! self::$machine_write && self::is_summary( $id ) ) {
				$stored = get_post( $id );
				if ( $stored instanceof WP_Post ) {
					$data['post_content'] = wp_slash( $stored->post_content );
					$data['post_title']   = wp_slash( $stored->post_title );
				}
			}
			$data['post_content_filtered'] = wp_slash( self::render( (string) wp_unslash( $data['post_content'] ) ) );
		}

		return $data;
	}

	/**
	 * Backstop for writers that bypass the abilities (for example `wp post
	 * create`): returning true makes wp_insert_post refuse the write.
	 *
	 * @param array<string, mixed> $postarr
	 */
	public static function refuse_block_markup( bool $maybe_empty, array $postarr ): bool {
		if ( self::POST_TYPE !== ( $postarr['post_type'] ?? '' ) ) {
			return $maybe_empty;
		}
		if ( self::has_block_markup( (string) wp_unslash( (string) ( $postarr['post_content'] ?? '' ) ) ) ) {
			_doing_it_wrong( __METHOD__, 'Memory bodies are Markdown; block markup is refused, not converted. Write through the memory/remember ability.', '0.1.0' );
			return true;
		}
		return $maybe_empty;
	}

	/**
	 * @param list<string> $caps
	 * @param array<int, mixed> $args
	 * @return list<string>
	 */
	public static function map_meta_cap( array $caps, string $cap, int $user_id, array $args ): array {
		if ( ! in_array( $cap, array( 'delete_post', 'edit_post' ), true ) || empty( $args[0] ) ) {
			return $caps;
		}
		$post = get_post( (int) $args[0] );
		if ( ! $post instanceof WP_Post || ! self::is_memory_or_its_revision( $post ) ) {
			return $caps;
		}
		if ( 'delete_post' === $cap ) {
			return array( 'do_not_allow' );
		}
		$memory_id = 'revision' === $post->post_type ? $post->post_parent : $post->ID;
		if ( self::is_summary( (int) $memory_id ) ) {
			return array( 'do_not_allow' );
		}
		return $caps;
	}

	/**
	 * Originals are sacred: `wp_delete_post` and `wp_trash_post` check no
	 * capability, so the refusal lives on their short-circuit filters.
	 */
	public static function refuse_deletion( mixed $short_circuit, mixed $post ): mixed {
		if ( $post instanceof WP_Post && self::is_memory_or_its_revision( $post ) ) {
			return false;
		}
		return $short_circuit;
	}

	public static function disable_block_editor( bool $use_block_editor, string $post_type ): bool {
		return self::POST_TYPE === $post_type ? false : $use_block_editor;
	}

	/**
	 * Runs a write as the machine, the only writer allowed to change a summary body.
	 *
	 * @template T
	 * @param callable(): T $write
	 * @return T
	 */
	public static function as_machine( callable $write ): mixed {
		$previous            = self::$machine_write;
		self::$machine_write = true;
		try {
			return $write();
		} finally {
			self::$machine_write = $previous;
		}
	}

	public static function validate_body( string $markdown ): ?WP_Error {
		if ( '' === trim( $markdown ) ) {
			return new WP_Error( 'wpmem_empty_body', 'A memory needs a Markdown body.', array( 'status' => 400 ) );
		}
		if ( self::has_block_markup( $markdown ) ) {
			return new WP_Error( 'wpmem_block_markup', 'Memory bodies are Markdown; block markup is refused, not converted.', array( 'status' => 400 ) );
		}
		return null;
	}

	public static function has_block_markup( string $markdown ): bool {
		return str_contains( $markdown, '<!-- wp:' );
	}

	/**
	 * Markdown to safe HTML: raw HTML is escaped, unsafe links dropped, and
	 * the result passes through KSES. Code blocks keep `<tags>` as text.
	 */
	public static function render( string $markdown ): string {
		self::$converter ??= new GithubFlavoredMarkdownConverter(
			array(
				'html_input'         => 'escape',
				'allow_unsafe_links' => false,
				'max_nesting_level'  => 50,
			)
		);
		return wp_kses_post( (string) self::$converter->convert( $markdown ) );
	}

	/**
	 * sha256 of the Markdown with line endings normalized and trailing
	 * newlines dropped. Trailing spaces stay: in Markdown they are a line break.
	 */
	public static function content_hash( string $markdown ): string {
		return hash( 'sha256', rtrim( str_replace( array( "\r\n", "\r" ), "\n", $markdown ), "\n" ) );
	}

	/**
	 * First non-empty line without Markdown markers, at most 120 characters.
	 */
	public static function title_from_body( string $markdown ): string {
		foreach ( preg_split( '/\R/u', $markdown ) ?: array() as $line ) {
			$line = trim( (string) preg_replace( '/^\s*(?:#{1,6}|[-*+>]|\d+[.)])\s+/u', '', $line ) );
			if ( '' !== $line ) {
				return mb_strlen( $line ) > 120 ? rtrim( mb_substr( $line, 0, 119 ) ) . '…' : $line;
			}
		}
		return 'Untitled memory';
	}

	public static function meta_key( string $name ): string {
		return self::META_PREFIX . $name;
	}

	public static function is_summary( int $post_id ): bool {
		return 'summary' === get_post_meta( $post_id, self::meta_key( 'kind' ), true );
	}

	private static function is_memory_or_its_revision( WP_Post $post ): bool {
		if ( self::POST_TYPE === $post->post_type ) {
			return true;
		}
		return 'revision' === $post->post_type
			&& $post->post_parent > 0
			&& self::POST_TYPE === get_post_type( $post->post_parent );
	}
}
