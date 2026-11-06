<?php
/**
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem\Tests\Unit;

use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use WP_Application_Passwords;
use WP_Error;
use WP_Post;
use WpMem\Abilities;
use WpMem\Capture;
use WpMem\Model;
use WpMem\Tests\Support\InMemoryChunkStore;
use WpMem\Tests\TestCase;

final class AbilitiesTest extends TestCase {

	/** @var array<string, mixed>|null The post array wp_insert_post received. */
	private ?array $inserted = null;

	protected function setUp(): void {
		parent::setUp();
		$this->inserted                     = null;
		WP_Application_Passwords::$passwords = array();
		Functions\stubs(
			array(
				'wp_slash'                           => static fn ( $value ) => self::slash( $value ),
				'get_current_user_id'                => 5,
				'get_user_meta'                      => '2026-11-04T06:00:00Z',
				'get_date_from_gmt'                  => static fn ( string $gmt ): string => $gmt,
				'get_posts'                          => array(),
			)
		);
		// stubs() reads a null value as "return the first argument"; this function takes none.
		Functions\when( 'rest_get_authenticated_app_password' )->justReturn( null );
		Functions\when( 'wp_insert_post' )->alias(
			function ( array $postarr ) {
				$this->inserted = $postarr;
				return 101;
			}
		);
	}

	private static function slash( mixed $value ): mixed {
		if ( is_array( $value ) ) {
			return array_map( array( self::class, 'slash' ), $value );
		}
		return is_string( $value ) ? addslashes( $value ) : $value;
	}

	/** @return array<string, mixed> */
	private function inserted_meta(): array {
		$meta = array();
		foreach ( (array) ( $this->inserted['meta_input'] ?? array() ) as $key => $value ) {
			$meta[ substr( $key, strlen( Model::META_PREFIX ) ) ] = is_string( $value ) ? stripslashes( $value ) : $value;
		}
		return $meta;
	}

	public function test_every_ability_name_follows_core_naming_and_is_complete(): void {
		foreach ( Abilities::definitions() as $name => $definition ) {
			$this->assertMatchesRegularExpression( '/^[a-z0-9-]+\/[a-z0-9-]+$/', $name, 'core allows only lowercase letters, digits and dashes' );
			$this->assertSame( Abilities::CATEGORY, $definition['category'] );
			$this->assertIsCallable( $definition['permission_callback'] );
			$this->assertIsCallable( $definition['execute_callback'] );
			$this->assertTrue( $definition['meta']['public'] );
			$this->assertTrue( $definition['meta']['show_in_rest'] );
		}
		$definitions = Abilities::definitions();
		$this->assertSame( 'tool', $definitions['memory/remember']['meta']['mcp']['type'] );
		$this->assertSame( 'resource', $definitions['memory/skill']['meta']['mcp']['type'] );
		$this->assertSame( Abilities::SKILL_URI, $definitions['memory/skill']['meta']['uri'] );
		$this->assertFalse( $definitions['memory/remember']['input_schema']['additionalProperties'] );
		$this->assertNotContains( 'human_confirmed', $definitions['memory/remember']['input_schema']['properties']['content_origin']['enum'] );
		$this->assertNotContains( 'summary', $definitions['memory/remember']['input_schema']['properties']['kind']['enum'] );
	}

	public function test_the_skill_names_exactly_the_registered_abilities(): void {
		$skill = (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . Abilities::SKILL_FILE );
		preg_match_all( '/`(memory\/[a-z0-9-]+)`/', $skill, $matches );

		$named = array_values( array_unique( $matches[1] ) );
		sort( $named );
		$registered = array_keys( Abilities::definitions() );
		sort( $registered );

		$this->assertSame( $registered, $named );
	}

	public function test_permission_callbacks_check_the_memory_capabilities(): void {
		Functions\expect( 'current_user_can' )->once()->with( 'publish_memories' )->andReturn( false );
		Functions\expect( 'current_user_can' )->twice()->with( 'read_memories' )->andReturn( true );
		$definitions = Abilities::definitions();

		$this->assertFalse( $definitions['memory/remember']['permission_callback']() );
		$this->assertTrue( $definitions['memory/get']['permission_callback']() );
		$this->assertTrue( $definitions['memory/skill']['permission_callback']() );
	}

	public function test_remember_stores_the_markdown_byte_for_byte_in_the_shared_space(): void {
		Functions\expect( 'wp_set_object_terms' )->once()->with( 101, Model::DEFAULT_SPACE, Model::SPACE_TAXONOMY );
		$markdown = "Decided: deploy to **staging** only.\n\n    C:\\deploy\\staging\n";

		$result = Abilities::remember(
			array(
				'content'    => $markdown,
				'kind'       => 'decision',
				'session_id' => 's-1',
				'harness'    => 'claude-code',
				'valid_from' => '2026-11-03T10:15:00Z',
			)
		);

		$this->assertSame( 101, $result['id'] );
		$this->assertSame( 'inserted', $result['status'] );
		$this->assertSame( $markdown, stripslashes( $this->inserted['post_content'] ) );
		$this->assertSame( Model::POST_TYPE, $this->inserted['post_type'] );
		$this->assertSame( 'publish', $this->inserted['post_status'] );
		$this->assertSame( 'Decided: deploy to **staging** only.', stripslashes( $this->inserted['post_title'] ) );
		$this->assertSame( '2026-11-03 10:15:00', $this->inserted['post_date_gmt'] );
		$meta = $this->inserted_meta();
		$this->assertSame( 'decision', $meta['kind'] );
		$this->assertSame( Model::content_hash( $markdown ), $meta['content_hash'] );
		$this->assertSame( '2026-11-03T10:15:00Z', $meta['valid_from'] );
		$this->assertFalse( $meta['unverified_origin'] );
	}

	public function test_a_user_said_constraint_without_a_confirmed_quote_is_lowered_and_flagged(): void {
		Functions\when( 'wp_set_object_terms' )->justReturn( array() );

		$result = Abilities::remember(
			array(
				'content'        => 'wp-mem files never live under ~/brain.',
				'kind'           => 'guideline',
				'content_origin' => 'user_said',
				'use_class'      => 'constraint',
				'quote'          => 'this should NOT be in brain',
				'session_id'     => '1eed010a',
			)
		);

		$this->assertSame( 'inferred', $result['content_origin'] );
		$this->assertSame( 'fact', $result['use_class'] );
		$this->assertTrue( $result['unverified_origin'] );
		$meta = $this->inserted_meta();
		$this->assertSame( 'user_said', $meta['asserted_origin'] );
		$this->assertSame( 'constraint', $meta['asserted_use_class'] );
		$this->assertSame( 'this should NOT be in brain', $meta['quote'] );
		$this->assertTrue( $meta['unverified_origin'] );
	}

	public function test_a_future_valid_from_is_kept_but_the_post_is_dated_now(): void {
		Functions\when( 'wp_set_object_terms' )->justReturn( array() );
		$future = gmdate( 'Y-m-d\\TH:i:s\\Z', time() + 7200 );

		Abilities::remember(
			array(
				'content'    => 'The move happens next week.',
				'valid_from' => $future,
			)
		);

		$this->assertSame( $future, $this->inserted_meta()['valid_from'] );
		$this->assertLessThanOrEqual( gmdate( 'Y-m-d H:i:s' ), $this->inserted['post_date_gmt'], 'a future post_date would hide the memory as a scheduled post' );
	}

	public function test_a_user_said_constraint_stands_when_a_hook_capture_has_the_quote(): void {
		Functions\when( 'wp_set_object_terms' )->justReturn( array() );
		$store = new InMemoryChunkStore();
		$store->insert(
			array(
				'capture_id' => 300,
				'seq'        => 1,
				'first_line' => 1,
				'last_line'  => 1,
				'status'     => 'stored',
			),
			'{"type":"user","promptSource":"typed","message":{"role":"user","content":"Ok, this is wrong, this should NOT be in brain."}}' . "\n"
		);
		Capture::use( new Capture( $store ) );
		// The hook capture lookup carries a meta_query; the dedupe lookups do not.
		Functions\when( 'get_posts' )->alias( static fn ( array $args ): array => isset( $args['meta_query'] ) ? array( 300 ) : array() );
		Functions\when( 'get_post_meta' )->alias( static fn ( int $id, string $key ): string => Model::meta_key( 'harness' ) === $key ? 'claude-code' : '' );

		try {
			$result = Abilities::remember(
				array(
					'content'        => 'wp-mem files never live under ~/brain.',
					'kind'           => 'guideline',
					'content_origin' => 'user_said',
					'use_class'      => 'constraint',
					'quote'          => 'this should NOT be in brain',
					'session_id'     => '1eed010a',
				)
			);
		} finally {
			Capture::use( null );
		}

		$this->assertSame( 'user_said', $result['content_origin'] );
		$this->assertSame( 'constraint', $result['use_class'] );
		$this->assertFalse( $result['unverified_origin'] );
	}

	/**
	 * @return array<string, array{string, string, bool, string, string, bool}>
	 */
	public static function grounding(): array {
		return array(
			'plain inference stands'           => array( 'inferred', 'fact', false, 'inferred', 'fact', false ),
			'tool output observation stands'   => array( 'tool_output', 'observation', false, 'tool_output', 'observation', false ),
			'unconfirmed user_said is lowered' => array( 'user_said', 'fact', false, 'inferred', 'fact', true ),
			'constraint from a tool is lowered' => array( 'tool_output', 'constraint', false, 'tool_output', 'fact', true ),
			'confirmed constraint stands'      => array( 'user_said', 'constraint', true, 'user_said', 'constraint', false ),
			'confirmed standing instruction'   => array( 'user_said', 'standing_instruction', true, 'user_said', 'standing_instruction', false ),
		);
	}

	#[DataProvider( 'grounding' )]
	public function test_the_grounding_rule( string $origin, string $class, bool $confirmed, string $want_origin, string $want_class, bool $want_flag ): void {
		$this->assertSame(
			array(
				'content_origin'    => $want_origin,
				'use_class'         => $want_class,
				'unverified_origin' => $want_flag,
			),
			Abilities::ground( $origin, $class, $confirmed )
		);
	}

	public function test_a_retry_with_the_same_client_request_id_returns_the_first_id_without_writing(): void {
		Functions\when( 'get_posts' )->alias(
			static fn ( array $query ): array => '_wpmem_client_request_id' === $query['meta_key'] && 'claude-sol:s-1:7' === $query['meta_value'] ? array( 77 ) : array()
		);
		Functions\expect( 'wp_insert_post' )->never();

		$result = Abilities::remember(
			array(
				'content'           => 'Anything',
				'client_request_id' => 'claude-sol:s-1:7',
			)
		);

		$this->assertSame(
			array(
				'id'     => 77,
				'status' => 'duplicate',
			),
			$result
		);
	}

	public function test_the_same_markdown_twice_is_one_memory(): void {
		$hash = Model::content_hash( "Same text\n" );
		Functions\when( 'get_posts' )->alias(
			static fn ( array $query ): array => '_wpmem_content_hash' === $query['meta_key'] && $hash === $query['meta_value'] ? array( 12 ) : array()
		);
		Functions\expect( 'wp_insert_post' )->never();

		$result = Abilities::remember( array( 'content' => "Same text\r\n" ) );

		$this->assertSame( 'duplicate', $result['status'] );
		$this->assertSame( 12, $result['id'] );
	}

	public function test_a_memory_holding_a_secret_is_quarantined_with_the_reason(): void {
		Functions\when( 'wp_set_object_terms' )->justReturn( array() );

		$result = Abilities::remember( array( 'content' => 'The key is sk' . '-ant-api03-' . str_repeat( 'Q7', 20 ) ) );

		$this->assertSame( 'quarantined', $result['status'] );
		$this->assertSame( 'secret_like:anthropic_key', $result['reason'] );
		$this->assertSame( 'quarantine', $this->inserted['post_status'] );
		$this->assertSame( 'secret_like:anthropic_key', $this->inserted_meta()['quarantine_reason'] );
	}

	public function test_block_markup_and_bad_dates_are_refused_before_any_write(): void {
		Functions\expect( 'wp_insert_post' )->never();

		$blocks = Abilities::remember( array( 'content' => '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->' ) );
		$date   = Abilities::remember(
			array(
				'content'    => 'x',
				'valid_from' => 'not a date',
			)
		);

		$this->assertInstanceOf( WP_Error::class, $blocks );
		$this->assertSame( 'wpmem_block_markup', $blocks->get_error_code() );
		$this->assertInstanceOf( WP_Error::class, $date );
		$this->assertSame( 'wpmem_invalid_date', $date->get_error_code() );
	}

	public function test_the_session_label_comes_from_the_application_password_used(): void {
		Functions\when( 'rest_get_authenticated_app_password' )->justReturn( 'uuid-1' );
		Functions\when( 'wp_set_object_terms' )->justReturn( array() );
		WP_Application_Passwords::$passwords[5]['uuid-1'] = array( 'name' => 'sol/claude-2026-11-04' );

		Abilities::remember( array( 'content' => 'x' ) );

		$this->assertSame( 'sol/claude-2026-11-04', $this->inserted_meta()['session_label'] );
	}

	public function test_get_returns_the_exact_markdown_and_typed_provenance(): void {
		$post = new WP_Post(
			array(
				'ID'                => 30,
				'post_type'         => Model::POST_TYPE,
				'post_status'       => 'superseded',
				'post_title'        => 'Whole-file uploads',
				'post_content'      => "Captures are whole files.\n",
				'post_author'       => '5',
				'post_date_gmt'     => '2026-11-02 22:29:00',
				'post_modified_gmt' => '2026-11-03 03:31:00',
			)
		);
		$meta = array(
			'_wpmem_kind'              => 'decision',
			'_wpmem_content_origin'    => 'user_said',
			'_wpmem_use_class'         => 'fact',
			'_wpmem_unverified_origin' => '',
			'_wpmem_superseded_by'     => '31',
			'_wpmem_valid_until'       => '2026-11-03T03:30:00Z',
		);
		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'get_post_meta' )->alias(
			static fn ( int $id, string $key, bool $single ) => $single ? ( $meta[ $key ] ?? '' ) : ( '_wpmem_derived_from' === $key ? array( '7', '8' ) : array() )
		);
		Functions\when( 'get_userdata' )->justReturn( (object) array( 'user_login' => 'claude-sol' ) );
		Functions\when( 'wp_get_object_terms' )->justReturn( array( 'shared' ) );
		Functions\when( 'wp_get_post_revisions' )->justReturn( array( 40, 41 ) );

		$result = Abilities::get( array( 'id' => 30 ) );

		$this->assertSame( "Captures are whole files.\n", $result['content'] );
		$this->assertSame( 'superseded', $result['status'] );
		$this->assertSame( 31, $result['superseded_by'] );
		$this->assertSame( array( 7, 8 ), $result['derived_from'] );
		$this->assertSame( 'claude-sol', $result['author'] );
		$this->assertSame( 'shared', $result['space'] );
		$this->assertSame( 2, $result['revisions'] );
		$this->assertFalse( $result['unverified_origin'] );
		$this->assertArrayNotHasKey( 'skill_offer', $result );
	}

	public function test_get_answers_404_for_a_missing_id_or_another_post_type(): void {
		Functions\when( 'get_post' )->alias( static fn ( int $id ) => 1 === $id ? new WP_Post( array( 'ID' => 1, 'post_type' => 'page' ) ) : null );

		foreach ( array( 1, 2 ) as $id ) {
			$error = Abilities::get( array( 'id' => $id ) );
			$this->assertInstanceOf( WP_Error::class, $error );
			$this->assertSame( 404, $error->get_error_data()['status'] );
		}
	}

	public function test_an_agent_is_offered_the_skill_until_it_reads_it(): void {
		$seen = '';
		Functions\when( 'get_user_meta' )->alias( static function () use ( &$seen ): string {
			return $seen;
		} );
		Functions\when( 'update_user_meta' )->alias( static function ( int $user, string $key, string $value ) use ( &$seen ): bool {
			$seen = $value;
			return true;
		} );
		Functions\when( 'wp_set_object_terms' )->justReturn( array() );

		$before = Abilities::remember( array( 'content' => 'first' ) );
		$skill  = Abilities::skill();
		$after  = Abilities::remember( array( 'content' => 'second' ) );

		$this->assertSame( Abilities::SKILL_OFFER, $before['skill_offer'] );
		$this->assertIsString( $skill );
		$this->assertStringStartsWith( "---\nname: wp-mem\n", $skill );
		$this->assertArrayNotHasKey( 'skill_offer', $after );
	}

	public function test_registration_uses_the_abilities_api_hooks(): void {
		Functions\expect( 'wp_register_ability_category' )->once()->with( Abilities::CATEGORY, Mockery::type( 'array' ) );
		Functions\expect( 'wp_register_ability' )->times( count( Abilities::definitions() ) );

		Abilities::register();
		Abilities::register_category();
		Abilities::register_abilities();

		$this->assertNotFalse( has_action( 'wp_abilities_api_categories_init', array( Abilities::class, 'register_category' ) ) );
		$this->assertNotFalse( has_action( 'wp_abilities_api_init', array( Abilities::class, 'register_abilities' ) ) );
	}
}
