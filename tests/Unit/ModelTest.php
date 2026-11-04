<?php
/**
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem\Tests\Unit;

use Brain\Monkey\Functions;
use Mockery;
use WP_Error;
use WP_Post;
use WpMem\Model;
use WpMem\Tests\TestCase;

final class ModelTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\stubs(
			array(
				'wp_slash'      => static fn ( $value ) => is_string( $value ) ? addslashes( $value ) : $value,
				'wp_unslash'    => static fn ( $value ) => is_string( $value ) ? stripslashes( $value ) : $value,
				'wp_kses_post'  => static fn ( string $html ): string => $html,
			)
		);
	}

	/**
	 * What wp_insert_post hands the filter after content_save_pre ran KSES.
	 *
	 * @return array<string, mixed>
	 */
	private function insert_data( string $post_type, string $sanitized_body, int $parent = 0 ): array {
		return array(
			'post_type'             => $post_type,
			'post_content'          => addslashes( $sanitized_body ),
			'post_title'            => 'A title',
			'post_content_filtered' => '',
			'post_parent'           => $parent,
		);
	}

	public function test_a_memory_body_is_stored_exactly_as_written_even_after_kses(): void {
		$markdown = "Use `<script>` tags only in code:\n\n```html\n<script>alert(1)</script>\n```\nC:\\path\\to\\file";
		$data     = $this->insert_data( Model::POST_TYPE, 'Use `` tags only in code: alert(1)' );

		$result = Model::filter_insert_data( $data, array(), array( 'post_content' => addslashes( $markdown ) ) );

		$this->assertSame( $markdown, stripslashes( $result['post_content'] ) );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', stripslashes( $result['post_content_filtered'] ) );
	}

	public function test_a_revision_of_a_memory_keeps_the_exact_bytes_too(): void {
		Functions\expect( 'get_post_type' )->once()->with( 42 )->andReturn( Model::POST_TYPE );
		$markdown = "<b>raw</b> stays\n";

		$result = Model::filter_insert_data(
			$this->insert_data( 'revision', 'raw stays', 42 ),
			array(),
			array( 'post_content' => addslashes( $markdown ) )
		);

		$this->assertSame( $markdown, stripslashes( $result['post_content'] ) );
		$this->assertSame( '', $result['post_content_filtered'] );
	}

	public function test_other_post_types_and_their_revisions_are_left_alone(): void {
		Functions\expect( 'get_post_type' )->once()->with( 7 )->andReturn( 'post' );
		$post     = $this->insert_data( 'post', 'sanitized' );
		$revision = $this->insert_data( 'revision', 'sanitized', 7 );

		$this->assertSame( $post, Model::filter_insert_data( $post, array(), array( 'post_content' => 'raw <script>' ) ) );
		$this->assertSame( $revision, Model::filter_insert_data( $revision, array(), array( 'post_content' => 'raw <script>' ) ) );
	}

	public function test_a_human_update_cannot_change_a_summary_body_or_title(): void {
		$stored = new WP_Post(
			array(
				'ID'           => 9,
				'post_type'    => Model::POST_TYPE,
				'post_title'   => 'Daily 2026-11-03',
				'post_content' => "- Decided X [[m:3]]\n",
			)
		);
		Functions\when( 'get_post_meta' )->justReturn( 'summary' );
		Functions\when( 'get_post' )->justReturn( $stored );

		$result = Model::filter_insert_data(
			$this->insert_data( Model::POST_TYPE, 'Edited by a human' ),
			array( 'ID' => 9 ),
			array( 'post_content' => 'Edited by a human' ),
			true
		);

		$this->assertSame( "- Decided X [[m:3]]\n", stripslashes( $result['post_content'] ) );
		$this->assertSame( 'Daily 2026-11-03', stripslashes( $result['post_title'] ) );
	}

	public function test_the_machine_may_rewrite_a_summary_body(): void {
		Functions\when( 'get_post_meta' )->justReturn( 'summary' );
		Functions\expect( 'get_post' )->never();

		$result = Model::as_machine(
			static fn (): array => Model::filter_insert_data(
				array(
					'post_type'    => Model::POST_TYPE,
					'post_content' => 'x',
					'post_title'   => 'Daily',
				),
				array( 'ID' => 9 ),
				array( 'post_content' => "- Regenerated [[m:4]]\n" ),
				true
			)
		);

		$this->assertSame( "- Regenerated [[m:4]]\n", stripslashes( $result['post_content'] ) );
	}

	public function test_block_markup_is_refused_by_the_ability_check_and_by_the_backstop(): void {
		$blocks = "<!-- wp:paragraph -->\n<p>Hi</p>\n<!-- /wp:paragraph -->";
		Functions\expect( '_doing_it_wrong' )->once();

		$error = Model::validate_body( $blocks );

		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'wpmem_block_markup', $error->get_error_code() );
		$this->assertTrue( Model::refuse_block_markup( false, array( 'post_type' => Model::POST_TYPE, 'post_content' => $blocks ) ) );
		$this->assertFalse( Model::refuse_block_markup( false, array( 'post_type' => 'post', 'post_content' => $blocks ) ) );
		$this->assertFalse( Model::refuse_block_markup( false, array( 'post_type' => Model::POST_TYPE, 'post_content' => '# Plain Markdown' ) ) );
	}

	public function test_an_empty_body_is_refused(): void {
		$error = Model::validate_body( "  \n\t" );

		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'wpmem_empty_body', $error->get_error_code() );
		$this->assertNull( Model::validate_body( 'Decided: staging only.' ) );
	}

	public function test_nobody_may_delete_a_memory_or_edit_a_summary(): void {
		$fact    = new WP_Post( array( 'ID' => 1, 'post_type' => Model::POST_TYPE ) );
		$summary = new WP_Post( array( 'ID' => 2, 'post_type' => Model::POST_TYPE ) );
		$other   = new WP_Post( array( 'ID' => 3, 'post_type' => 'post' ) );
		Functions\when( 'get_post' )->alias( static fn ( int $id ) => array( 1 => $fact, 2 => $summary, 3 => $other )[ $id ] );
		Functions\when( 'get_post_meta' )->alias( static fn ( int $id ) => 2 === $id ? 'summary' : 'fact' );

		$this->assertSame( array( 'do_not_allow' ), Model::map_meta_cap( array( 'delete_others_memories' ), 'delete_post', 5, array( 1 ) ) );
		$this->assertSame( array( 'do_not_allow' ), Model::map_meta_cap( array( 'edit_others_memories' ), 'edit_post', 5, array( 2 ) ) );
		$this->assertSame( array( 'edit_others_memories' ), Model::map_meta_cap( array( 'edit_others_memories' ), 'edit_post', 5, array( 1 ) ) );
		$this->assertSame( array( 'delete_others_posts' ), Model::map_meta_cap( array( 'delete_others_posts' ), 'delete_post', 5, array( 3 ) ) );
		$this->assertSame( array( 'read' ), Model::map_meta_cap( array( 'read' ), 'read_post', 5, array( 1 ) ) );
	}

	public function test_deleting_or_trashing_a_memory_or_its_revision_is_short_circuited(): void {
		Functions\when( 'get_post_type' )->alias( static fn ( int $id ) => 10 === $id ? Model::POST_TYPE : 'page' );
		$memory   = new WP_Post( array( 'ID' => 10, 'post_type' => Model::POST_TYPE ) );
		$revision = new WP_Post( array( 'ID' => 11, 'post_type' => 'revision', 'post_parent' => 10 ) );
		$page     = new WP_Post( array( 'ID' => 12, 'post_type' => 'page' ) );
		$page_rev = new WP_Post( array( 'ID' => 13, 'post_type' => 'revision', 'post_parent' => 12 ) );

		$this->assertFalse( Model::refuse_deletion( null, $memory ) );
		$this->assertFalse( Model::refuse_deletion( null, $revision ) );
		$this->assertNull( Model::refuse_deletion( null, $page ) );
		$this->assertNull( Model::refuse_deletion( null, $page_rev ) );
	}

	public function test_the_content_hash_ignores_line_endings_and_trailing_newlines_but_not_trailing_spaces(): void {
		$hash = Model::content_hash( "line one\nline two" );

		$this->assertSame( $hash, Model::content_hash( "line one\r\nline two\r\n\r\n" ) );
		$this->assertNotSame( $hash, Model::content_hash( "line one  \nline two" ) );
		$this->assertSame( 64, strlen( $hash ) );
	}

	public function test_rendering_escapes_raw_html_and_drops_unsafe_links(): void {
		$html = Model::render( "<div onclick=\"x()\">hi</div>\n\n[click](javascript:alert(1)) and [ok](https://example.com)\n\n- [ ] task" );

		$this->assertStringNotContainsString( '<div onclick', $html );
		$this->assertStringContainsString( '&lt;div onclick', $html );
		$this->assertStringNotContainsString( 'javascript:', $html );
		$this->assertStringContainsString( 'href="https://example.com"', $html );
		$this->assertStringContainsString( 'type="checkbox"', $html );
	}

	public function test_the_title_comes_from_the_first_line_without_markdown_markers(): void {
		$this->assertSame( 'Deploy to staging only', Model::title_from_body( "\n\n## Deploy to staging only\nbecause..." ) );
		$this->assertSame( 'First item', Model::title_from_body( '- First item' ) );
		$this->assertSame( 120, mb_strlen( Model::title_from_body( str_repeat( 'é', 300 ) ) ) );
		$this->assertSame( 'Untitled memory', Model::title_from_body( "\n \n" ) );
	}

	public function test_the_post_type_has_no_rest_route_no_editor_and_no_create_screen(): void {
		Functions\expect( 'register_post_type' )->once()->with(
			Model::POST_TYPE,
			Mockery::on(
				static function ( array $args ): bool {
					return false === $args['show_in_rest']
						&& false === $args['public']
						&& ! in_array( 'editor', $args['supports'], true )
						&& in_array( 'revisions', $args['supports'], true )
						&& 'do_not_allow' === $args['capabilities']['create_posts']
						&& 'read_memories' === $args['capabilities']['read'];
				}
			)
		);
		Functions\expect( 'register_taxonomy' )->twice();
		Functions\expect( 'register_post_status' )->times( 3 );
		Functions\expect( 'register_post_meta' )->times( count( Model::META ) + count( Model::MULTI_META ) );

		Model::register_types();

		$this->assertFalse( Model::disable_block_editor( true, Model::POST_TYPE ) );
		$this->assertTrue( Model::disable_block_editor( true, 'post' ) );
	}

	public function test_roles_get_their_capabilities_and_nobody_gets_a_delete_capability(): void {
		$granted = array();
		$role    = static function ( string $name ) use ( &$granted ): object {
			return new class( $name, $granted ) {
				/** @param array<string, list<string>> $granted */
				public function __construct( private string $name, private array &$granted ) {}
				public function add_cap( string $cap ): void {
					$this->granted[ $this->name ][] = $cap;
				}
			};
		};
		Functions\expect( 'add_role' )->twice();
		Functions\when( 'get_role' )->alias( $role );

		Model::sync_roles();

		$this->assertSame( array( 'read', 'capture_memories' ), $granted[ Model::ROLE_HOOK ] );
		$this->assertContains( 'publish_memories', $granted[ Model::ROLE_AGENT ] );
		$this->assertNotContains( 'manage_options', $granted[ Model::ROLE_AGENT ] );
		foreach ( $granted as $caps ) {
			foreach ( $caps as $cap ) {
				$this->assertStringStartsNotWith( 'delete_', $cap );
			}
		}
	}

	public function test_upgrades_run_once_per_model_version(): void {
		$GLOBALS['wpdb'] = new class() {
			public string $prefix = 'wp_';
			public function get_charset_collate(): string {
				return 'DEFAULT CHARACTER SET utf8mb4';
			}
		};
		Functions\expect( 'get_option' )->twice()->andReturn( 0, Model::MODEL_VERSION );
		Functions\expect( 'dbDelta' )->once()->with( Mockery::type( 'array' ) );
		Functions\expect( 'add_role' )->twice();
		Functions\when( 'get_role' )->justReturn( null );
		Functions\expect( 'term_exists' )->once()->andReturn( null );
		Functions\expect( 'wp_insert_term' )->once()->with( 'Shared', Model::SPACE_TAXONOMY, Mockery::type( 'array' ) );
		Functions\expect( 'update_option' )->once()->with( Model::VERSION_OPTION, Model::MODEL_VERSION, false );

		Model::maybe_upgrade();
		Model::maybe_upgrade();

		$this->addToAssertionCount( 1 );
	}
}
