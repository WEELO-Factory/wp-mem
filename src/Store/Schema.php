<?php
/**
 * The plugin's two tables, created and upgraded with dbDelta.
 *
 * `memory_capture_chunks` holds every uploaded transcript delta, outside
 * wp_posts and outside the document root: a managed host serves wp-content
 * and honours no deny rule a plugin can rely on. Bodies are gzip, base64
 * encoded in a LONGTEXT column so the same SQL runs on MySQL, MariaDB and the
 * SQLite translation layer (WordPress Playground and Studio), at a third more
 * bytes than a BLOB.
 *
 * `memory_dream_units` records each unit of dreaming work, (stage, capture,
 * day, first line): its lease, what it read, what it cost and what it wrote.
 * `est_tokens` is the plugin's own estimate of a stage-1 unit's filtered
 * text, kept next to the provider's count so status can calibrate the one
 * by the other. `changes` records the status changes a unit makes, with the
 * values they replace, before it makes them, so a unit that dies halfway can
 * be undone (O3).
 * What is digested is read from here, never copied into capture meta (A4).
 *
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem\Store;

final class Schema {

	public const CHUNKS = 'memory_capture_chunks';
	public const UNITS  = 'memory_dream_units';

	public static function chunks(): string {
		global $wpdb;
		return $wpdb->prefix . self::CHUNKS;
	}

	public static function units(): string {
		global $wpdb;
		return $wpdb->prefix . self::UNITS;
	}

	/**
	 * CREATE TABLE statements in the shape dbDelta parses: one column per
	 * line, two spaces after PRIMARY KEY, KEY rather than INDEX.
	 *
	 * @return list<string>
	 */
	public static function statements( string $prefix, string $collate ): array {
		$chunks = $prefix . self::CHUNKS;
		$units  = $prefix . self::UNITS;
		return array(
			"CREATE TABLE {$chunks} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
capture_id bigint(20) unsigned NOT NULL,
seq int(10) unsigned NOT NULL,
first_line int(10) unsigned NOT NULL,
last_line int(10) unsigned NOT NULL,
status varchar(20) NOT NULL DEFAULT 'stored',
source varchar(20) NOT NULL DEFAULT '',
sha256 char(64) NOT NULL DEFAULT '',
bytes bigint(20) unsigned NOT NULL DEFAULT 0,
stored_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
redactions int(10) unsigned NOT NULL DEFAULT 0,
attempts int(10) unsigned NOT NULL DEFAULT 1,
first_gmt datetime NULL,
last_gmt datetime NULL,
reason varchar(191) NOT NULL DEFAULT '',
uploader bigint(20) unsigned NOT NULL DEFAULT 0,
created_gmt datetime NOT NULL,
body longtext NULL,
PRIMARY KEY  (id),
UNIQUE KEY capture_seq (capture_id,seq),
KEY capture_lines (capture_id,first_line),
KEY status_created (status,created_gmt)
) {$collate};",
			"CREATE TABLE {$units} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
stage varchar(20) NOT NULL,
space varchar(64) NOT NULL DEFAULT 'shared',
capture_id bigint(20) unsigned NOT NULL DEFAULT 0,
day date NOT NULL,
first_line int(10) unsigned NOT NULL DEFAULT 0,
last_line int(10) unsigned NOT NULL DEFAULT 0,
status varchar(20) NOT NULL DEFAULT 'started',
lease_token char(32) NOT NULL DEFAULT '',
lease_expires_gmt datetime NULL,
attempts int(10) unsigned NOT NULL DEFAULT 1,
input_hash char(64) NOT NULL DEFAULT '',
model varchar(128) NOT NULL DEFAULT '',
prompt_version varchar(32) NOT NULL DEFAULT '',
tokens_in int(10) unsigned NOT NULL DEFAULT 0,
tokens_out int(10) unsigned NOT NULL DEFAULT 0,
est_tokens int(10) unsigned NOT NULL DEFAULT 0,
cost_usd decimal(12,6) NULL,
output_ids longtext NULL,
changes longtext NULL,
error text NULL,
started_gmt datetime NOT NULL,
finished_gmt datetime NULL,
PRIMARY KEY  (id),
UNIQUE KEY unit (stage,space,capture_id,day,first_line),
KEY capture_day_status (capture_id,day,status),
KEY stage_day (stage,day)
) {$collate};",
		);
	}

	public static function install(): void {
		global $wpdb;
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		dbDelta( self::statements( $wpdb->prefix, $wpdb->get_charset_collate() ) );
	}
}
