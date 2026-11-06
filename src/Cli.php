<?php
/**
 * `wp memory <verb>`: one WP-CLI command per registered ability, plus the
 * owner's commands.
 *
 * The agent commands are generated from `Abilities::definitions()`, so the
 * verb list exists once (eng review A5), and they run the ability itself
 * through `wp_get_ability()->execute()`, never its callback. Every agent verb
 * needs WP-CLI's global `--user` (eng review D16): without a WordPress user
 * there is no principal for the permission check or the provenance. It goes
 * before `memory`, as in `wp --user=claude-sol memory get --id=12`: hosts
 * that run WP-CLI in strict args mode, Pressable among them, read global
 * options only before the command.
 *
 * The owner commands, `dream`, `status`, `backfill` and `capture-export`, need a user
 * with `manage_options`, which the agent role lacks, and are absent from
 * the agent skill (D16).
 *
 * @package WpMem
 */

declare(strict_types=1);

namespace WpMem;

use WP_CLI;
use WP_Error;
use WpMem\Dream\Runner;
use WpMem\Store\ChunkStore;

final class Cli {

	private const PREFIX = 'memory/';

	public static function register(): void {
		foreach ( Abilities::definitions() as $name => $definition ) {
			$verb = substr( $name, strlen( self::PREFIX ) );
			WP_CLI::add_command(
				'memory ' . $verb,
				static function ( array $args, array $assoc_args ) use ( $name, $definition ): void {
					unset( $args );
					self::run( $name, $definition, $assoc_args, static fn (): string => (string) stream_get_contents( STDIN ) );
				},
				array(
					'shortdesc' => self::first_sentence( (string) $definition['description'] ),
					'synopsis'  => self::synopsis( $definition ),
				)
			);
		}

		WP_CLI::add_command(
			'memory dream',
			array( self::class, 'dream' ),
			array(
				'shortdesc' => 'Run the dreamer now: what is due (the default), stage 1 alone, or one closed day.',
				'synopsis'  => array(
					array(
						'type'        => 'flag',
						'name'        => 'due',
						'optional'    => true,
						'description' => 'Stage 1, then the dailies of the last three closed days: the 03:05 run.',
					),
					array(
						'type'        => 'flag',
						'name'        => 'stage1',
						'optional'    => true,
						'description' => 'Only digest undigested transcript lines.',
					),
					array(
						'type'        => 'assoc',
						'name'        => 'day',
						'optional'    => true,
						'description' => 'A closed day, YYYY-MM-DD: digest it, then write or refresh its daily, whatever its earlier attempts.',
					),
					array(
						'type'        => 'flag',
						'name'        => 'accept-loss',
						'optional'    => true,
						'description' => 'With --day: accept a re-dream that drops more than a quarter of the ids the valid daily cites.',
					),
					array(
						'type'        => 'assoc',
						'name'        => 'reset',
						'optional'    => true,
						'description' => 'Comma-separated capture ids, or all: stage 1 reads them again from their first line. What it wrote before is retired, never deleted. Nothing is dreamed until the next stage-1 run.',
					),
				),
			)
		);
		WP_CLI::add_command(
			'memory status',
			array( self::class, 'status' ),
			array(
				'shortdesc' => 'Backlog, upload gaps, conflicts, failed units, the week of dailies, tokens and the schedule, as JSON.',
				'synopsis'  => array(
					array(
						'type'        => 'flag',
						'name'        => 'tokens',
						'optional'    => true,
						'description' => 'Also estimate, per day, the tokens stage 1 would spend on what it has not read yet, held backfills included. Reads every undigested line.',
					),
				),
			)
		);
		WP_CLI::add_command(
			'memory backfill',
			array( self::class, 'backfill' ),
			array(
				'shortdesc' => 'List the captures a backfill holds, or release them so stage 1 reads them.',
				'synopsis'  => array(
					array(
						'type'        => 'assoc',
						'name'        => 'release',
						'optional'    => true,
						'value'       => array(
							'optional' => true,
							'name'     => 'capture-ids',
						),
						'description' => 'Release every held capture, or only these comma-separated capture ids. Check wp memory status --tokens first.',
					),
				),
			)
		);
		WP_CLI::add_command(
			'memory capture-export',
			array( self::class, 'capture_export' ),
			array(
				'shortdesc' => 'Print a capture\'s stored transcript, redacted, one line per transcript line.',
				'synopsis'  => array(
					array(
						'type'        => 'positional',
						'name'        => 'capture-id',
						'description' => 'The capture post id.',
					),
				),
			)
		);
	}

	/**
	 * @param list<string>         $args
	 * @param array<string, mixed> $assoc_args
	 */
	public static function dream( array $args, array $assoc_args ): void {
		unset( $args );
		self::owner( 'dream' );
		$runner = Runner::instance();
		if ( isset( $assoc_args['reset'] ) ) {
			$ids = 'all' === $assoc_args['reset'] ? array_keys( Capture::instance()->chunks()->held_by_capture() ) : array_values( array_filter( array_map( 'intval', explode( ',', (string) $assoc_args['reset'] ) ) ) );
			if ( array() === $ids ) {
				WP_CLI::error( '--reset takes capture ids, comma-separated, or all.' );
			}
			$report = $runner->reset( array_map( 'intval', $ids ) );
		} elseif ( isset( $assoc_args['day'] ) ) {
			$day  = (string) $assoc_args['day'];
			$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $day );
			if ( false === $date || $date->format( 'Y-m-d' ) !== $day ) {
				WP_CLI::error( '--day must be a date as YYYY-MM-DD.' );
			}
			$report = $runner->dream_day( $day, null, true, isset( $assoc_args['accept-loss'] ) );
		} elseif ( isset( $assoc_args['stage1'] ) ) {
			$report = $runner->stage1( 50 );
		} else {
			$report = $runner->due();
		}
		WP_CLI::line( self::json( $report ) );
	}

	/**
	 * @param list<string>         $args
	 * @param array<string, mixed> $assoc_args
	 */
	public static function status( array $args, array $assoc_args ): void {
		unset( $args );
		self::owner( 'status' );
		$runner = Runner::instance();
		$status = $runner->status();
		if ( isset( $assoc_args['tokens'] ) ) {
			$status['backlog_tokens'] = $runner->token_estimate();
		}
		WP_CLI::line( self::json( $status ) );
	}

	/**
	 * @param list<string>         $args
	 * @param array<string, mixed> $assoc_args
	 */
	public static function backfill( array $args, array $assoc_args ): void {
		unset( $args );
		self::owner( 'backfill' );
		$runner = Runner::instance();
		if ( ! array_key_exists( 'release', $assoc_args ) ) {
			WP_CLI::line( self::json( array( 'held_for_review' => $runner->held_for_review() ) ) );
			return;
		}
		$ids = true === $assoc_args['release'] ? null : array_values( array_filter( array_map( 'intval', explode( ',', (string) $assoc_args['release'] ) ) ) );
		WP_CLI::line( self::json( array( 'released' => $runner->release( $ids ) ) ) );
	}

	/**
	 * The stored lines in order; a line too large to upload prints as a JSON placeholder, so line numbers hold.
	 *
	 * @param list<string>         $args
	 * @param array<string, mixed> $assoc_args
	 */
	public static function capture_export( array $args, array $assoc_args ): void {
		unset( $assoc_args );
		self::owner( 'capture-export' );
		$id = (int) ( $args[0] ?? 0 );
		if ( 'capture' !== get_post_meta( $id, Model::meta_key( 'kind' ), true ) ) {
			WP_CLI::error( "{$id} is not a capture." );
		}
		$chunks = Capture::instance()->chunks();
		foreach ( $chunks->rows( $id, ChunkStore::HELD ) as $row ) {
			if ( 'oversize' === $row['status'] ) {
				for ( $line = (int) $row['first_line']; $line <= (int) $row['last_line']; $line++ ) {
					WP_CLI::line(
						(string) wp_json_encode(
							array(
								'wpmem'  => 'oversize',
								'line'   => $line,
								'bytes'  => (int) $row['bytes'],
								'reason' => (string) $row['reason'],
							)
						)
					);
				}
				continue;
			}
			WP_CLI::line( rtrim( (string) $chunks->text( (int) $row['id'] ), "\n" ) );
		}
	}

	private static function owner( string $command ): void {
		if ( get_current_user_id() < 1 || ! current_user_can( 'manage_options' ) ) {
			WP_CLI::error( "wp memory {$command} is an owner command: run it as wp --user=<an administrator> memory {$command}." );
		}
	}

	/**
	 * @param mixed $value
	 */
	private static function json( mixed $value ): string {
		return (string) wp_json_encode( $value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * @param array<string, mixed> $definition
	 * @param array<string, mixed> $assoc_args
	 * @param callable(): string   $read_stdin
	 */
	public static function run( string $name, array $definition, array $assoc_args, callable $read_stdin ): void {
		$verb = substr( $name, strlen( self::PREFIX ) );
		if ( get_current_user_id() < 1 ) {
			WP_CLI::error( "wp memory {$verb} needs --user: run it as wp --user=<agent user> memory {$verb}, so it runs as a named WordPress user." );
		}

		$format = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : null;
		unset( $assoc_args['format'] );
		$input = self::input( $verb, $definition, $assoc_args, $read_stdin );

		$ability = wp_get_ability( $name );
		if ( null === $ability ) {
			WP_CLI::error( "The ability {$name} is not registered. Is the Abilities API available (WordPress 6.9+)?" );
		}
		$result = $ability->execute( isset( $definition['input_schema'] ) ? $input : null );
		if ( $result instanceof WP_Error ) {
			WP_CLI::error( $result->get_error_code() . ': ' . $result->get_error_message() );
		}

		if ( is_string( $result ) && 'json' !== $format ) {
			WP_CLI::line( $result );
			return;
		}
		WP_CLI::line( self::json( $result ) );
	}

	/**
	 * Builds the WP-CLI synopsis from the ability's input schema.
	 *
	 * @param array<string, mixed> $definition
	 * @return list<array<string, mixed>>
	 */
	public static function synopsis( array $definition ): array {
		$schema   = (array) ( $definition['input_schema'] ?? array() );
		$required = (array) ( $schema['required'] ?? array() );
		$synopsis = array();
		foreach ( (array) ( $schema['properties'] ?? array() ) as $property => $spec ) {
			$entry = array(
				'type'        => 'assoc',
				'name'        => (string) $property,
				// `content` may also come from stdin with --content=-.
				'optional'    => 'content' === $property || ! in_array( $property, $required, true ),
				'description' => (string) ( $spec['description'] ?? $property ),
			);
			if ( isset( $spec['enum'] ) ) {
				$entry['options'] = array_values( (array) $spec['enum'] );
			}
			$synopsis[] = $entry;
		}
		$synopsis[] = array(
			'type'        => 'assoc',
			'name'        => 'format',
			'optional'    => true,
			'options'     => array( 'json', 'text' ),
			'description' => 'json for structured replies (the default), text for the raw skill.',
		);
		return $synopsis;
	}

	/**
	 * @param array<string, mixed> $definition
	 * @param array<string, mixed> $assoc_args
	 * @param callable(): string   $read_stdin
	 * @return array<string, mixed>
	 */
	private static function input( string $verb, array $definition, array $assoc_args, callable $read_stdin ): array {
		$properties = (array) ( $definition['input_schema']['properties'] ?? array() );
		$input      = array();
		foreach ( $assoc_args as $key => $value ) {
			if ( ! isset( $properties[ $key ] ) ) {
				WP_CLI::error( "wp memory {$verb} has no --{$key} option." );
			}
			$input[ $key ] = self::coerce( (string) ( $properties[ $key ]['type'] ?? 'string' ), $value );
		}
		if ( isset( $input['content'] ) && '-' === $input['content'] ) {
			$input['content'] = $read_stdin();
		}
		return $input;
	}

	private static function coerce( string $type, mixed $value ): mixed {
		switch ( $type ) {
			case 'integer':
				return false !== filter_var( $value, FILTER_VALIDATE_INT ) ? (int) $value : $value;
			case 'number':
				return is_numeric( $value ) ? (float) $value : $value;
			case 'boolean':
				return filter_var( $value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE ) ?? $value;
			default:
				return is_string( $value ) ? $value : (string) $value;
		}
	}

	private static function first_sentence( string $text ): string {
		$end = strpos( $text, '. ' );
		return false === $end ? $text : substr( $text, 0, $end + 1 );
	}
}
