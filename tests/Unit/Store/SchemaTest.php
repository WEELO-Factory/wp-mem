<?php
/**
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem\Tests\Unit\Store;

use Brain\Monkey\Functions;
use WpMem\Store\Schema;
use WpMem\Tests\TestCase;

final class SchemaTest extends TestCase {

	public function test_the_tables_carry_the_indexes_the_protocol_and_the_runner_read(): void {
		[ $chunks, $units ] = Schema::statements( 'wp_', 'DEFAULT CHARACTER SET utf8mb4' );

		$this->assertStringStartsWith( 'CREATE TABLE wp_memory_capture_chunks (', $chunks );
		$this->assertStringContainsString( 'UNIQUE KEY capture_seq (capture_id,seq)', $chunks, 'one row per capture and seq (P2)' );
		$this->assertStringContainsString( 'KEY capture_lines (capture_id,first_line)', $chunks );
		$this->assertStringContainsString( 'body longtext NULL', $chunks, 'base64 gzip in text, so SQLite runs the same SQL' );

		$this->assertStringStartsWith( 'CREATE TABLE wp_memory_dream_units (', $units );
		$this->assertStringContainsString( 'UNIQUE KEY unit (stage,space,capture_id,day,first_line)', $units, 'the unique key is the lease' );
		$this->assertStringContainsString( 'KEY capture_day_status (capture_id,day,status)', $units, 'P2' );

		foreach ( array( $chunks, $units ) as $statement ) {
			// dbDelta needs two spaces after PRIMARY KEY and one column per line.
			$this->assertStringContainsString( "PRIMARY KEY  (id),\n", $statement );
			$this->assertStringEndsWith( ') DEFAULT CHARACTER SET utf8mb4;', $statement );
		}
	}

	public function test_install_hands_both_statements_to_dbdelta(): void {
		$GLOBALS['wpdb'] = new class() {
			public string $prefix = 'wp_7_';
			public function get_charset_collate(): string {
				return 'COLLATE utf8mb4_unicode_ci';
			}
		};
		Functions\expect( 'dbDelta' )->once()->with( Schema::statements( 'wp_7_', 'COLLATE utf8mb4_unicode_ci' ) );

		Schema::install();

		$this->assertSame( 'wp_7_memory_capture_chunks', Schema::chunks() );
		$this->assertSame( 'wp_7_memory_dream_units', Schema::units() );
	}
}
